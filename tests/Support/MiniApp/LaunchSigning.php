<?php

declare(strict_types=1);

namespace Tests\Support\MiniApp;

/**
 * Подписанные payload'ы запуска для тестов. Алгоритмы зеркалят документацию
 * платформ (а не реализацию верификаторов): расхождение = тест красный.
 */
trait LaunchSigning
{
    protected function tgInitData(
        string $botToken,
        int $userId,
        ?int $authDate = null,
        ?string $queryId = null,
        string $firstName = 'Max',
    ): string {
        $params = [
            'user' => rawurlencode(json_encode(['id' => $userId, 'first_name' => $firstName], JSON_THROW_ON_ERROR)),
            'auth_date' => rawurlencode((string) ($authDate ?? time())),
            'query_id' => rawurlencode($queryId ?? (string) bin2hex(random_bytes(8))),
        ];
        ksort($params);

        $dataCheckString = implode("\n", array_map(
            static fn (string $k, string $v): string => $k.'='.$v,
            array_keys($params),
            array_values($params),
        ));
        $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $params['hash'] = hash_hmac('sha256', $dataCheckString, $secret);
        ksort($params);

        return implode('&', array_map(
            static fn (string $k, string $v): string => $k.'='.$v,
            array_keys($params),
            array_values($params),
        ));
    }

    protected function maxWebAppData(
        string $botToken,
        int $userId,
        ?int $authDate = null,
        ?string $queryId = null,
    ): string {
        $decoded = [
            'auth_date' => (string) ($authDate ?? time()),
            'chat' => json_encode(['id' => 9000, 'type' => 'DIALOG'], JSON_THROW_ON_ERROR),
            'query_id' => $queryId ?? (string) bin2hex(random_bytes(8)),
            'user' => json_encode(['id' => $userId, 'first_name' => 'Max'], JSON_THROW_ON_ERROR),
        ];
        ksort($decoded);

        $launchParams = implode("\n", array_map(
            static fn (string $k, string $v): string => $k.'='.$v,
            array_keys($decoded),
            array_values($decoded),
        ));
        $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $decoded['hash'] = hash_hmac('sha256', $launchParams, $secret);
        ksort($decoded);

        $pairs = [];
        foreach ($decoded as $k => $v) {
            $pairs[] = $k.'='.rawurlencode($v);
        }

        return implode('&', $pairs);
    }
}
