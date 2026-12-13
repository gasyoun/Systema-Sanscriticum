<?php

declare(strict_types=1);

namespace App\Support\MiniApp;

use App\Models\MiniAppLaunch;

/**
 * Журнал запусков мини-приложения (аналитика). Пишет best-effort:
 * недоступность журнала никогда не должна ломать вход.
 * 152-ФЗ: храним только числовой id платформы, username не пишем, сам
 * payload не пишем; ip — только sha256-хэш с app-ключом.
 */
final class LaunchRecorder
{
    public static function record(
        Platform $platform,
        ?string $externalId,
        ?int $userId,
        string $outcome,
        string $ip,
    ): void {
        try {
            MiniAppLaunch::query()->create([
                'platform' => $platform->value,
                'external_id' => $externalId !== '' ? $externalId : null,
                'user_id' => $userId,
                'outcome' => $outcome,
                'ip_hash' => hash('sha256', $ip.config('app.key')),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
