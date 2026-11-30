<?php

namespace App\Tests;

use App\Lotto\RunStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class RunStoreTest extends TestCase
{
    public function testHistoryAndMutationAreIsolatedByVerifiedUser(): void
    {
        $store = new RunStore(':memory:');
        $run = $store->create('101', [1, 2, 3, 4, 5, 6]);
        self::assertCount(1, $store->history('101'));
        self::assertSame([], $store->history('202'));
        $this->expectException(NotFoundHttpException::class);
        $store->mutate('202', $run['id'], 0, static fn ($run) => $run);
    }

    public function testRetryDoesNotRepeatCompletedBatch(): void
    {
        $store = new RunStore(':memory:');
        $run = $store->create('101', [1, 2, 3, 4, 5, 6]);
        $calls = 0;
        $change = static function ($run) use (&$calls) { $calls++; $run['attempts'] += 100; return $run; };
        $first = $store->mutate('101', $run['id'], 0, $change);
        $retry = $store->mutate('101', $run['id'], 0, $change);
        self::assertSame(1, $calls);
        self::assertSame(100, $retry['attempts']);
        self::assertSame($first, $retry);
    }

    public function testOnlyOneUnfinishedRunPerAccount(): void
    {
        $store = new RunStore(':memory:');
        $store->create('101', [1, 2, 3, 4, 5, 6]);
        $this->expectException(ConflictHttpException::class);
        $store->create('101', [7, 8, 9, 10, 11, 12]);
    }

    public function testTrafficLimitAppliesPerUser(): void
    {
        $store = new RunStore(':memory:');
        $store->consume('101', 'test', 1, 3600);
        $store->consume('202', 'test', 1, 3600);
        $this->expectException(TooManyRequestsHttpException::class);
        $store->consume('101', 'test', 1, 3600);
    }
}
