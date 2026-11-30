<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

final class TelegramAuth
{
    public function __construct(
        private readonly string $botToken,
        private readonly string $allowedIds,
        private readonly bool $demoEnabled,
        private readonly string $environment,
    ) {}

    public function isDemo(Request $request): bool
    {
        return $this->demoEnabled && $this->environment === 'dev'
            && in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true);
    }

    public function user(Request $request): array
    {
        if ($this->isDemo($request)) {
            return ['id' => 'local-demo', 'first_name' => 'Роман', 'demo' => true];
        }
        if ($this->botToken === '') {
            throw new AccessDeniedHttpException('Кабінет ще не налаштовано.');
        }
        $header = $request->headers->get('Authorization', '');
        if (!str_starts_with($header, 'tma ') || strlen($header) > 16384) {
            throw new UnauthorizedHttpException('tma', 'Відкрий Lotto через кнопку в Telegram.');
        }
        return $this->validate(substr($header, 4), time());
    }

    public function validate(string $initData, int $now): array
    {
        // Parse strictly: duplicate keys must not change the data being authenticated.
        $data = [];
        foreach (explode('&', $initData) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                throw new UnauthorizedHttpException('tma', 'Некоректні дані Telegram.');
            }
            $key = urldecode($parts[0]);
            if ($key === '' || array_key_exists($key, $data)) {
                throw new UnauthorizedHttpException('tma', 'Некоректні дані Telegram.');
            }
            $data[$key] = urldecode($parts[1]);
        }
        $hash = $data['hash'] ?? '';
        unset($data['hash']);
        ksort($data, SORT_STRING);
        $lines = [];
        foreach ($data as $key => $value) {
            $lines[] = $key.'='.$value;
        }
        $secret = hash_hmac('sha256', $this->botToken, 'WebAppData', true);
        $expected = hash_hmac('sha256', implode("\n", $lines), $secret);
        if ($this->botToken === '' || !hash_equals($expected, $hash)) {
            throw new UnauthorizedHttpException('tma', 'Не вдалося перевірити авторизацію Telegram.');
        }
        $date = $data['auth_date'] ?? '';
        if (!ctype_digit($date) || (int) $date > $now + 30 || $now - (int) $date > 3600) {
            throw new UnauthorizedHttpException('tma', 'Сесія завершилась. Перевідкрий Lotto в Telegram.');
        }
        try {
            $user = json_decode($data['user'] ?? '', true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new UnauthorizedHttpException('tma', 'Не вдалося визначити користувача.');
        }
        if (!is_array($user) || !isset($user['id']) || !is_int($user['id']) || $user['id'] <= 0) {
            throw new UnauthorizedHttpException('tma', 'Не вдалося визначити користувача.');
        }
        $allowlist = array_values(array_filter(array_map('trim', explode(',', $this->allowedIds)), static fn (string $id) => $id !== ''));
        if ($allowlist !== [] && !in_array((string) $user['id'], $allowlist, true)) {
            throw new AccessDeniedHttpException('Це приватний кабінет. Доступ є лише у власника.');
        }
        return ['id' => (string) $user['id'], 'first_name' => (string) ($user['first_name'] ?? 'Власник'), 'demo' => false];
    }
}
