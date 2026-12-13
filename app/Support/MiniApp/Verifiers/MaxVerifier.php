<?php

declare(strict_types=1);

namespace App\Support\MiniApp\Verifiers;

use App\Support\MiniApp\LaunchData;
use App\Support\MiniApp\Platform;

/**
 * Проверка данных запуска мини-приложения MAX (параметр `WebAppData`):
 *   secret_key = HMAC_SHA256(key="WebAppData", msg=bot_token)
 *   hash       = hex(HMAC_SHA256(secret_key, launch_params))
 * где launch_params — пары `key=value` с URL-ДЕКОДИРОВАННЫМИ значениями,
 * отсортированные по ключу, разделитель `\n`, без поля `hash`; каждый
 * параметр обязан встречаться ровно один раз.
 *
 * Источник: https://dev.max.ru/docs/webapps/validation/ (абстрактный алгоритм
 * и примеры кода). Дополнительно: свежесть auth_date ≤ ttl.
 */
final class MaxVerifier
{
    public static function verify(string $raw, string $botToken, int $ttlSeconds): ?LaunchData
    {
        if ($raw === '' || $botToken === '') {
            return null;
        }

        // Дубликаты ключей (включая hash) запрещены документацией MAX.
        $pairs = [];
        $hash = null;
        foreach (explode('&', $raw) as $chunk) {
            if ($chunk === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $chunk, 2), 2, '');
            $decoded = rawurldecode($value);
            if ($key === 'hash') {
                if ($hash !== null) {
                    return null;
                }
                $hash = $decoded;

                continue;
            }
            if (array_key_exists($key, $pairs)) {
                return null; // параметр встречается не ровно один раз
            }
            $pairs[$key] = $decoded;
        }

        if ($hash === null || $hash === '') {
            return null;
        }

        ksort($pairs);
        $launchParams = implode("\n", array_map(
            static fn (string $key, string $value): string => $key.'='.$value,
            array_keys($pairs),
            array_values($pairs),
        ));

        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $expected = hash_hmac('sha256', $launchParams, $secretKey);

        if (! hash_equals($expected, $hash)) {
            return null;
        }

        $user = json_decode($pairs['user'] ?? '', true);
        $userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
        if ($userId <= 0) {
            return null;
        }

        $authDate = is_numeric($pairs['auth_date'] ?? null) ? (int) $pairs['auth_date'] : null;
        if ($authDate === null || abs(time() - $authDate) > $ttlSeconds) {
            return null;
        }

        $queryId = $pairs['query_id'] ?? null;

        return new LaunchData(
            Platform::Max,
            (string) $userId,
            $authDate,
            is_string($queryId) && $queryId !== '' ? $queryId : null,
            null,
        );
    }
}
