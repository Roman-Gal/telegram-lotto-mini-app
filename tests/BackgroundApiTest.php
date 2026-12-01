<?php

namespace App\Tests;

use App\Lotto\BackgroundWorker;
use App\Lotto\RunStore;
use App\Lotto\Simulator;
use App\Telegram\BotClient;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;

final class BackgroundApiTest extends WebTestCase
{
    public function testServerModeCannotBeAdvancedByClientAndSupportsPauseResumeStop(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $store = new RunStore(':memory:');
        static::getContainer()->set(RunStore::class, $store);
        $headers = ['HTTP_AUTHORIZATION' => 'tma '.TelegramData::signed(), 'CONTENT_TYPE' => 'application/json'];
        $client->request('POST', '/api/runs', server: $headers, content: '{"ticket":[1,2,3,4,5,49],"mode":"background","notify":true}');
        self::assertResponseStatusCodeSame(201);
        $run = json_decode($client->getResponse()->getContent(), true);
        $path = '/api/runs/'.$run['id'];
        self::assertSame('background', $run['mode']);
        self::assertTrue($run['notify']);
        $client->request('POST', $path.'/advance', server: $headers, content: '{"version":0}');
        self::assertResponseStatusCodeSame(409);
        $client->request('POST', $path.'/pause', server: $headers, content: '{"version":0}');
        self::assertResponseIsSuccessful();
        self::assertSame('paused', json_decode($client->getResponse()->getContent(), true)['status']);
        self::assertNull($store->nextBackgroundRun());
        $client->request('POST', $path.'/resume', server: $headers, content: '{"version":1}');
        self::assertResponseIsSuccessful();
        self::assertSame('running', json_decode($client->getResponse()->getContent(), true)['status']);
        $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'tma '.TelegramData::signed(202)]);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $path.'/stop', server: $headers, content: '{"version":2}');
        self::assertResponseIsSuccessful();
        self::assertSame('stopped', json_decode($client->getResponse()->getContent(), true)['status']);
        self::assertNull($store->nextBackgroundRun());
        self::assertNull($store->claimNotification(time()));
    }

    public function testNotificationMustBeBooleanAndRequiresBackgroundMode(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        static::getContainer()->set(RunStore::class, new RunStore(':memory:'));
        $headers = ['HTTP_AUTHORIZATION' => 'tma '.TelegramData::signed(), 'CONTENT_TYPE' => 'application/json'];
        foreach (['{"ticket":[1,2,3,4,5,6],"notify":true}', '{"ticket":[1,2,3,4,5,6],"mode":"background","notify":"false"}', '{"ticket":[1,2,3,4,5,6],"mode":"other"}'] as $body) {
            $client->request('POST', '/api/runs', server: $headers, content: $body);
            self::assertResponseStatusCodeSame(400);
        }
    }

    public function testWinningBackgroundResultIsReadableInCabinetAfterWorkerTick(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $store = new RunStore(':memory:');
        static::getContainer()->set(RunStore::class, $store);
        $headers = ['HTTP_AUTHORIZATION' => 'tma '.TelegramData::signed(), 'CONTENT_TYPE' => 'application/json'];
        $client->request('POST', '/api/runs', server: $headers, content: '{"ticket":[1,2,3,4,5,49],"mode":"background","notify":true}');
        self::assertResponseStatusCodeSame(201);
        $simulator = new Simulator();
        $worker = new BackgroundWorker($store, $simulator, new BotClient(new MockHttpClient(), '123456:test-only-token'));
        $mask = $simulator->mask([1, 2, 3, 4, 5, 49]);
        $worker->advanceOne(static fn () => $mask);
        $client->request('GET', '/api/cabinet', server: $headers);
        self::assertResponseIsSuccessful();
        $run = json_decode($client->getResponse()->getContent(), true)['runs'][0];
        self::assertSame('won', $run['status']);
        self::assertSame('pending', $run['notificationStatus']);
        self::assertSame(1, $run['attempts']);
    }
}
