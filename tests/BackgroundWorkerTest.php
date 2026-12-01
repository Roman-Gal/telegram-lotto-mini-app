<?php

namespace App\Tests;

use App\Command\BackgroundWorkerCommand;
use App\Lotto\BackgroundWorker;
use App\Lotto\RunStore;
use App\Lotto\Simulator;
use App\Telegram\BotClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BackgroundWorkerTest extends TestCase
{
    private function worker(RunStore $store, ?callable $response = null): BackgroundWorker
    {
        $http = new MockHttpClient($response ?? static fn () => new MockResponse('{"ok":true,"result":{"message_id":1}}'));
        return new BackgroundWorker($store, new Simulator(), new BotClient($http, '123456:test-only-token'));
    }

    private function win(RunStore $store, bool $notify = true): array
    {
        $run = $store->create('101', [1, 2, 3, 4, 5, 49], 'background', $notify);
        $mask = (new Simulator())->mask($run['ticket']);
        return $this->worker($store)->advanceOne(static fn () => $mask);
    }

    public function testServerAdvancesWithoutAnyBrowserRequestsAndIgnoresForegroundRuns(): void
    {
        $store = new RunStore(':memory:');
        $foreground = $store->create('202', [1, 2, 3, 4, 5, 49]);
        self::assertNull($store->nextBackgroundRun());
        $run = $store->create('101', [1, 2, 3, 4, 5, 49], 'background');
        $mask = (new Simulator())->mask([7, 8, 9, 10, 11, 12]);
        $this->worker($store)->advanceOne(static fn () => $mask);
        self::assertSame(25000, $store->find('101', $run['id'])['attempts']);
        self::assertSame(0, $store->find('202', $foreground['id'])['attempts']);
    }

    public function testWinningResultQueuesOneNotificationForItsVerifiedOwner(): void
    {
        $store = new RunStore(':memory:');
        $run = $this->win($store);
        $requests = [];
        $worker = $this->worker($store, static function ($method, $url, $options) use (&$requests) {
            $requests[] = json_decode($options['body'], true);
            return new MockResponse('{"ok":true,"result":{"message_id":1}}');
        });
        self::assertTrue($worker->deliverOne());
        self::assertFalse($worker->deliverOne());
        self::assertCount(1, $requests);
        self::assertSame('101', $requests[0]['chat_id']);
        self::assertStringContainsString('run_'.$run['id'], $requests[0]['reply_markup']['inline_keyboard'][0][0]['url']);
        self::assertSame('sent', $store->find('101', $run['id'])['notificationStatus']);
    }

    public function testNotificationIsNotQueuedWithoutOptIn(): void
    {
        $store = new RunStore(':memory:');
        $this->win($store, false);
        self::assertNull($store->claimNotification(time()));
    }

    public function testFairQueueRotatesBetweenAccounts(): void
    {
        $store = new RunStore(':memory:');
        $store->create('101', [1, 2, 3, 4, 5, 6], 'background');
        $store->create('202', [7, 8, 9, 10, 11, 12], 'background');
        self::assertSame('101', $store->nextBackgroundRun()['owner']);
        self::assertSame('202', $store->nextBackgroundRun()['owner']);
        self::assertSame('101', $store->nextBackgroundRun()['owner']);
    }

    public function testPauseDuringCalculationIsNotOverwrittenByWorker(): void
    {
        $store = new RunStore(':memory:');
        $run = $store->create('101', [1, 2, 3, 4, 5, 6], 'background', true);
        $mask = (new Simulator())->mask($run['ticket']);
        $paused = false;
        $worker = $this->worker($store);
        $worker->advanceOne(static function () use ($store, $run, $mask, &$paused) {
            if (!$paused) {
                $store->mutate('101', $run['id'], 0, static function ($state) { $state['status'] = 'paused'; return $state; });
                $paused = true;
            }
            return $mask;
        });
        $saved = $store->find('101', $run['id']);
        self::assertSame('paused', $saved['status']);
        self::assertSame(0, $saved['attempts']);
        self::assertNull($store->nextBackgroundRun());
        self::assertNull($store->claimNotification(time()));
        $store->mutate('101', $run['id'], $saved['version'], static function ($state) { $state['status'] = 'running'; return $state; });
        self::assertNotNull($store->nextBackgroundRun());
    }

    public function testBlockedBotDoesNotLoseWinningResultOrRetryForever(): void
    {
        $store = new RunStore(':memory:');
        $run = $this->win($store);
        $worker = $this->worker($store, static fn () => new MockResponse('{"ok":false,"error_code":403}', ['http_code' => 403]));
        $worker->deliverOne();
        self::assertSame('won', $store->find('101', $run['id'])['status']);
        self::assertSame('failed', $store->find('101', $run['id'])['notificationStatus']);
        self::assertFalse($worker->deliverOne(time() + 100000));
    }

    public function testRetryAfterIsHonored(): void
    {
        $store = new RunStore(':memory:');
        $run = $this->win($store);
        $calls = 0;
        $worker = $this->worker($store, static function () use (&$calls) {
            return ++$calls === 1
                ? new MockResponse('{"ok":false,"error_code":429,"parameters":{"retry_after":120}}', ['http_code' => 429])
                : new MockResponse('{"ok":true,"result":{"message_id":1}}');
        });
        self::assertTrue($worker->deliverOne(1000));
        self::assertFalse($worker->deliverOne(1119));
        self::assertTrue($worker->deliverOne(1120));
        self::assertSame('sent', $store->find('101', $run['id'])['notificationStatus']);
    }

    public function testExpiredLeaseCannotBeAcknowledgedByOldWorker(): void
    {
        $store = new RunStore(':memory:');
        $run = $this->win($store);
        $old = $store->claimNotification(1000);
        self::assertNull($store->claimNotification(1059));
        $new = $store->claimNotification(1061);
        $store->finishNotification($old, now: 1061);
        self::assertSame('sending', $store->find('101', $run['id'])['notificationStatus']);
        $store->finishNotification($new, now: 1062);
        self::assertSame('sent', $store->find('101', $run['id'])['notificationStatus']);
    }

    public function testRepeatedWorkerCrashesEventuallyExhaustDelivery(): void
    {
        $store = new RunStore(':memory:');
        $run = $this->win($store);
        for ($i = 0; $i < 5; $i++) {
            self::assertNotNull($store->claimNotification(1000 + $i * 61));
        }
        self::assertNull($store->claimNotification(1400));
        self::assertSame('failed', $store->find('101', $run['id'])['notificationStatus']);
    }

    public function testSecondWorkerExitsWhenLockIsHeld(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lotto-worker-lock-');
        $lock = fopen($path, 'c');
        flock($lock, LOCK_EX);
        try {
            $tester = new CommandTester(new BackgroundWorkerCommand($this->worker(new RunStore(':memory:')), $path));
            self::assertSame(0, $tester->execute(['--once' => true]));
            self::assertStringContainsString('Another Lotto worker', $tester->getDisplay());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            unlink($path);
        }
    }

    public function testLegacyRunsAreNotEnqueuedAndBackgroundProgressSurvivesReopening(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lotto-background-db-');
        try {
            $legacy = new \PDO('sqlite:'.$path);
            $legacy->exec('CREATE TABLE runs (id TEXT PRIMARY KEY, owner TEXT NOT NULL, created_at TEXT NOT NULL, state TEXT NOT NULL)');
            $insert = $legacy->prepare('INSERT INTO runs VALUES (?, ?, ?, ?)');
            $insert->execute(['legacy', '202', '2026-11-30', json_encode(['id' => 'legacy', 'ticket' => [1, 2, 3, 4, 5, 6], 'status' => 'running', 'attempts' => 42, 'version' => 0])]);
            $insert = $legacy = null;
            $store = new RunStore($path);
            self::assertSame('foreground', $store->find('202', 'legacy')['mode']);
            self::assertNull($store->nextBackgroundRun());
            $run = $store->create('101', [1, 2, 3, 4, 5, 49], 'background');
            unset($store);
            $reopened = new RunStore($path);
            $mask = (new Simulator())->mask([7, 8, 9, 10, 11, 12]);
            $this->worker($reopened)->advanceOne(static fn () => $mask);
            self::assertSame(25000, $reopened->find('101', $run['id'])['attempts']);
            self::assertSame(42, $reopened->find('202', 'legacy')['attempts']);
        } finally {
            unset($store, $reopened, $legacy, $insert);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) unlink($file);
            }
        }
    }
}
