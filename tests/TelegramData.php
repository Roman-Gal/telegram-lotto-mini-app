<?php

namespace App\Tests;

final class TelegramData
{
    public static function signed(int $id = 101, ?int $date = null, array $extra = []): string
    {
        $data = array_merge([
            'auth_date' => (string) ($date ?? time()),
            'query_id' => 'test-query',
            'user' => json_encode(['id' => $id, 'first_name' => 'Тест'], JSON_UNESCAPED_UNICODE),
        ], $extra);
        ksort($data);
        $check = implode("\n", array_map(static fn ($key) => $key.'='.$data[$key], array_keys($data)));
        $secret = hash_hmac('sha256', '123456:test-only-token', 'WebAppData', true);
        $data['hash'] = hash_hmac('sha256', $check, $secret);
        return http_build_query($data, '', '&', PHP_QUERY_RFC3986);
    }
}
