<?php

namespace App\Lotto;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class Simulator
{
    public const COMBINATIONS = 13_983_816;
    public const BATCH_SIZE = 25_000;

    public function ticket(mixed $numbers): array
    {
        if (!is_array($numbers) || !array_is_list($numbers) || count($numbers) !== 6) {
            throw new BadRequestHttpException('Вибери рівно шість різних чисел від 1 до 49.');
        }
        foreach ($numbers as $number) {
            if (!is_int($number) || $number < 1 || $number > 49) {
                throw new BadRequestHttpException('Числа мають бути цілими, від 1 до 49.');
            }
        }
        if (count(array_unique($numbers)) !== 6) {
            throw new BadRequestHttpException('Числа у квитку мають бути різними.');
        }
        sort($numbers, SORT_NUMERIC);
        return $numbers;
    }

    public function mask(array $numbers): int
    {
        $mask = 0;
        foreach ($numbers as $number) {
            $mask |= 1 << ($number - 1);
        }
        return $mask;
    }

    public function draw(): int
    {
        $mask = 0;
        for ($count = 0; $count < 6;) {
            $bit = 1 << random_int(0, 48);
            if (($mask & $bit) === 0) {
                $mask |= $bit;
                $count++;
            }
        }
        return $mask;
    }

    public function numbers(int $mask): array
    {
        $numbers = [];
        for ($i = 0; $i < 49; $i++) {
            if (($mask & (1 << $i)) !== 0) {
                $numbers[] = $i + 1;
            }
        }
        return $numbers;
    }

    // A bounded batch keeps HTTP requests short even when a win takes millions of draws.
    public function advance(array $run, int $limit = self::BATCH_SIZE, ?callable $draw = null): array
    {
        if ($run['status'] !== 'running') {
            return $run;
        }
        $draw ??= $this->draw(...);
        $ticket = $this->mask($run['ticket']);
        $started = hrtime(true);
        for ($i = 0; $i < $limit; $i++) {
            $mask = $draw();
            $matches = substr_count(decbin($mask & $ticket), '1');
            $run['attempts']++;
            $run['matches'][$matches]++;
            $run['bestMatch'] = max($run['bestMatch'], $matches);
            if ($i >= $limit - 10 || $matches === 6) {
                $run['lastDraw'] = $this->numbers($mask);
            }
            if ($matches === 6) {
                $run['status'] = 'won';
                $run['afterWin'] = [];
                for ($j = 0; $j < 10; $j++) {
                    $run['afterWin'][] = $this->numbers($draw());
                }
                break;
            }
            if ($i % 1000 === 999 && hrtime(true) - $started >= 300_000_000) {
                $run['lastDraw'] = $this->numbers($mask);
                break;
            }
        }
        $run['computeMs'] += (hrtime(true) - $started) / 1_000_000;
        $run['updatedAt'] = gmdate('c');
        return $run;
    }
}
