<?php

declare(strict_types=1);

namespace App\Support\MiniApp;

use App\Models\MiniAppToken;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Запасная сессия мини-приложения: WebView (особенно VK-iframe на десктопе)
 * теряет cookie — токен в localStorage позволяет тихо перелогиниться.
 * Сам токен не хранится, только sha256-хэш. Выдаётся ИСКЛЮЧИТЕЛЬНО после
 * проверенной подписи запуска; отзывается при выходе.
 */
final class MiniTokenIssuer
{
    public function issue(User $user, Platform $platform): string
    {
        $raw = Str::random(40);

        MiniAppToken::query()->create([
            'user_id' => $user->id,
            'platform' => $platform->value,
            'token_hash' => hash('sha256', $raw),
            'expires_at' => now()->addMinutes((int) config('miniapp.token_ttl_minutes', 43200)),
        ]);

        return $raw;
    }

    public function resolve(string $raw): ?User
    {
        if (strlen($raw) < 20) {
            return null;
        }

        $token = MiniAppToken::query()
            ->where('token_hash', hash('sha256', $raw))
            ->first();

        if ($token === null || $token->expires_at->isPast()) {
            return null;
        }

        $token->last_used_at = now();
        $token->save();

        return $token->user;
    }

    public function revokeAll(User $user): void
    {
        MiniAppToken::query()->where('user_id', $user->id)->delete();
    }
}
