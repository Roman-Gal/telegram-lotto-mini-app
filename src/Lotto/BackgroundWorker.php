<?php

namespace App\Lotto;

use App\Telegram\BotClient;
use App\Telegram\TelegramException;

final class BackgroundWorker
{
    public function __construct(private readonly RunStore $store, private readonly Simulator $simulator, private readonly BotClient $bot) {}

    public function advanceOne(?callable $draw = null): ?array
    {
        $job = $this->store->nextBackgroundRun();
        if ($job === null) {
            return null;
        }
        $run = $job['run'];
        if ($run['status'] !== 'running' || ($run['mode'] ?? '') !== 'background') {
            return $run;
        }
        // Compute outside the write transaction. A concurrent pause/stop wins the version check.
        $updated = $this->simulator->advance($run, Simulator::BATCH_SIZE, $draw);
        return $this->store->mutate($job['owner'], $run['id'], $run['version'], static fn () => $updated);
    }

    public function deliverOne(?int $now = null): bool
    {
        $now ??= time();
        $job = $this->store->claimNotification($now);
        if ($job === null) {
            return false;
        }
        try {
            $run = $this->store->find($job['owner'], $job['run_id']);
            $numbers = implode(' · ', array_map(static fn (int $number) => sprintf('%02d', $number), $run['ticket']));
            $attempts = number_format($run['attempts'], 0, ',', ' ');
            $this->bot->call('sendMessage', [
                'chat_id' => $job['owner'],
                'text' => "Твоя шістка випала!\n".$numbers."\nРозіграшів до збігу: ".$attempts."\nРезультат збережено у твоїй історії Lotto.",
                'reply_markup' => ['inline_keyboard' => [[[
                    'text' => 'Переглянути результат',
                    'url' => 'https://t.me/Lotto_6_numberes_bot?startapp=run_'.$run['id'],
                ]]]],
            ]);
            $this->store->finishNotification($job, now: $now);
        } catch (TelegramException $error) {
            $this->store->finishNotification($job, $error->errorCode, $error->retryAfter, $now);
        } catch (\Throwable) {
            // No token-bearing transport URLs or raw exception messages in worker output.
            $this->store->finishNotification($job, 0, 60, $now);
        }
        return true;
    }
}
