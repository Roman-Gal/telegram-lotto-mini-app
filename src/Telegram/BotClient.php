<?php

namespace App\Telegram;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BotClient
{
    public function __construct(private readonly HttpClientInterface $http, private readonly string $botToken) {}

    public function call(string $method, array $parameters = []): mixed
    {
        if (!preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $this->botToken)) {
            throw new \RuntimeException('Configure TELEGRAM_BOT_TOKEN in the private environment file.');
        }
        try {
            $response = $this->http->request('POST', 'https://api.telegram.org/bot'.$this->botToken.'/'.$method, [
                'json' => $parameters, 'timeout' => 10, 'max_duration' => 15,
            ]);
            $body = $response->toArray(false);
        } catch (\Throwable) {
            // Transport error messages can contain the token-bearing URL; never expose them.
            throw new TelegramException();
        }
        if (!($body['ok'] ?? false)) {
            throw new TelegramException((int) ($body['error_code'] ?? 0), max(0, (int) ($body['parameters']['retry_after'] ?? 0)));
        }
        return $body['result'];
    }
}
