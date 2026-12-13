<?php

declare(strict_types=1);

namespace App\Support\MiniApp\Verifiers;

use App\Support\MiniApp\LaunchData;
use App\Support\MiniApp\Platform;

/**
 * Проверка параметров запуска VK Mini Apps:
 *   строка  = параметры с префиксом `vk_`, ksort, http_build_query
 *   sign    = base64url без паддинга от HMAC_SHA256(строка, secure_key)
 * Сравнение с переданным `sign` через hash_equals; опционально сверяем
 * vk_app_id с настроенным (защита от чужих приложений на том же URL).
 *
 * Источник: https://dev.vk.ru/ru/development/launch/launch-params-sign
 * (PHP-пример использует parse_str + http_build_query — повторяем его).
 *
 * У VK нет auth_date/query_id в параметрах запуска: свежесть не проверить,
 * replay-защита — только одноразовостью сессионного cookie. Это осознанное
 * ограничение платформы, а не пропуск (см. risks в плане мини-приложения).
 */
final class VkVerifier
{
    public static function verify(string $query, string $secureKey, ?string $appId = null): ?LaunchData
    {
        if ($query === '' || $secureKey === '') {
            return null;
        }

        parse_str($query, $params);
        if (! is_array($params)) {
            return null;
        }

        $sign = $params['sign'] ?? null;
        if (! is_string($sign) || $sign === '') {
            return null;
        }

        if ($appId !== null && $appId !== '' && (string) ($params['vk_app_id'] ?? '') !== (string) $appId) {
            return null;
        }

        $vkParams = [];
        foreach ($params as $key => $value) {
            if (str_starts_with((string) $key, 'vk_')) {
                $vkParams[$key] = $value;
            }
        }

        if ($vkParams === []) {
            return null;
        }

        ksort($vkParams);
        $queryString = http_build_query($vkParams);
        $expected = rtrim(
            strtr(base64_encode(hash_hmac('sha256', $queryString, $secureKey, true)), '+/', '-_'),
            '=',
        );

        if (! hash_equals($expected, $sign)) {
            return null;
        }

        $userId = (string) ($vkParams['vk_user_id'] ?? '');
        if (! ctype_digit($userId) || ((int) $userId) <= 0) {
            return null;
        }

        return new LaunchData(
            Platform::Vk,
            $userId,
            null,
            null,
            is_string($params['vk_ref'] ?? null) && $params['vk_ref'] !== '' ? (string) $params['vk_ref'] : null,
        );
    }
}
