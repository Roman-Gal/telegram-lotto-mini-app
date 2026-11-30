<?php

namespace App\Tests;

use App\Lotto\RunStore;
use App\Lotto\Simulator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class SimulatorTest extends TestCase
{
    public function testDrawsContainSixDistinctNumbersWithinRange(): void
    {
        $simulator = new Simulator();
        for ($i = 0; $i < 100; $i++) {
            $numbers = $simulator->numbers($simulator->draw());
            self::assertCount(6, $numbers);
            self::assertCount(6, array_unique($numbers));
            self::assertGreaterThanOrEqual(1, min($numbers));
            self::assertLessThanOrEqual(49, max($numbers));
        }
        self::assertSame([1, 2, 3, 4, 5, 49], $simulator->ticket([49, 5, 4, 3, 2, 1]));
    }

    public function testDuplicateTicketsAreRejected(): void
    {
        $this->expectException(BadRequestHttpException::class);
        (new Simulator())->ticket([1, 1, 2, 3, 4, 5]);
    }

    public function testBatchesStopAtWinAndGenerateTenFurtherDraws(): void
    {
        $simulator = new Simulator();
        $run = (new RunStore(':memory:'))->create('101', [1, 2, 3, 4, 5, 49]);
        $winning = $simulator->mask($run['ticket']);
        $miss = $simulator->mask([7, 8, 9, 10, 11, 12]);
        $calls = 0;
        $result = $simulator->advance($run, 100, static function () use (&$calls, $winning, $miss) {
            return ++$calls === 3 ? $winning : $miss;
        });
        self::assertSame('won', $result['status']);
        self::assertSame(3, $result['attempts']);
        self::assertSame(2, $result['matches'][0]);
        self::assertSame(1, $result['matches'][6]);
        self::assertSame($run['ticket'], $result['lastDraw']);
        self::assertCount(10, $result['afterWin']);
        self::assertSame(13, $calls);
    }

    public function testUnfinishedBatchCountsEveryDrawAndBestMatch(): void
    {
        $simulator = new Simulator();
        $run = (new RunStore(':memory:'))->create('101', [1, 2, 3, 4, 5, 49]);
        $draw = $simulator->mask([1, 2, 3, 4, 7, 8]);
        $result = $simulator->advance($run, 20, static fn () => $draw);
        self::assertSame(20, $result['attempts']);
        self::assertSame(20, array_sum($result['matches']));
        self::assertSame(4, $result['bestMatch']);
        self::assertSame('running', $result['status']);
    }
}
