<?php

declare(strict_types=1);

namespace App\Support\MiniApp\Verifiers;

use App\Support\MiniApp\LaunchData;
use App\Support\MiniApp\Platform;

/**
 * Проверка подписи Telegram WebApp `initData` (query-string):
 *   secret_key = HMAC_SHA256(key="WebAppData", msg=bot_token)
 *   hash       = hex(HMAC_SHA256(secret_key, data_check_string))
 * где data_check_string — пары `key=value` (значения БЕЗ декодирования, как
 * пришли), отсортированные по ключу, разделитель `\n`, без поля `hash`.
 *
 * Источник: https://core.telegram.org/bots/webapps (validating initData).
 * Дополнительно: свежесть auth_date ≤ ttl и ровно один `hash` в строке.
 */
final class TelegramVerifier
{
    public static function verify(string $raw, string $botToken, int $ttlSeconds): ?LaunchData
    {
        if ($raw === '' || $botToken === '') {
            return null;
        }

        $pairs = self::rawPairs($raw);
        if ($pairs === null) {
            return null;
        }

        $hash = null;
        $withoutHash = [];
        foreach ($pairs as [$key, $value]) {
            if ($key === 'hash') {
                if ($hash !== null) { // дубль hash → отказ
                    return null;
                }
                $hash = $value;

                continue;
            }
            $withoutHash[] = [$key, $value];
        }

        if ($hash === null || $hash === '') {
            return null;
        }

        usort($withoutHash, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        $dataCheckString = implode("\n", array_map(
            static fn (array $pair): string => $pair[0].'='.$pair[1],
            $withoutHash,
        ));

        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $expected = hash_hmac('sha256', $dataCheckString, $secretKey);

        if (! hash_equals($expected, $hash)) {
            return null;
        }

        $user = self::decodedField($pairs, 'user');
        $userId = $user !== null ? (int) ($user['id'] ?? 0) : 0;
        if ($userId <= 0) {
            return null;
        }

        $authDateRaw = self::decodedField($pairs, 'auth_date');
        $authDate = is_numeric($authDateRaw) ? (int) $authDateRaw : null;
        if ($authDate === null || abs(time() - $authDate) > $ttlSeconds) {
            return null;
        }

        $queryId = self::decodedField($pairs, 'query_id');
        $startParam = self::decodedField($pairs, 'start_param');

        return new LaunchData(
            Platform::Telegram,
            (string) $userId,
            $authDate,
            is_string($queryId) && $queryId !== '' ? $queryId : null,
            is_string($startParam) && $startParam !== '' ? $startParam : null,
        );
    }

    /**
     * Разбор `k1=v1&k2=v2` в пары с СЫРЫМИ значениями (без декодирования —
     * подпись считается по ним). null при пустой строке.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private static function rawPairs(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }

        $pairs = [];
        foreach (explode('&', $raw) as $chunk) {
            if ($chunk === '') {
                continue;
            }
            $parts = explode('=', $chunk, 2);
            $pairs[] = [$parts[0], $parts[1] ?? ''];
        }

        return $pairs;
    }

    /** Значение поля с URL-декодированием; JSON-поля — как массив. */
    private static function decodedField(array $pairs, string $needle): mixed
    {
        foreach ($pairs as [$key, $value]) {
            if ($key !== $needle) {
                continue;
            }
            $decoded = rawurldecode($value);
            $json = json_decode($decoded, true);

            return is_array($json) ? $json : $decoded;
        }

        return null;
    }
}
