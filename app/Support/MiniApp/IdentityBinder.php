<?php

declare(strict_types=1);

namespace App\Support\MiniApp;

use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Связь «пользователь мессенджера» ↔ «пользователь кабинета».
 *
 * Правила записи (жёсткие, см. план мини-приложения data.md §3):
 *  - привязка пишется ТОЛЬКО в пустое поле users.* или при совпадении;
 *  - чужой id не перезаписывается никогда — конфликт логируется и отдаётся false;
 *  - поиск: сначала users.<колонка>, затем social_accounts (OAuth-вход).
 */
final class IdentityBinder
{
    public function findUser(Platform $platform, string $externalId): ?User
    {
        $column = $platform->column();

        $user = User::query()->where($column, $externalId)->first();
        if ($user !== null) {
            return $user;
        }

        return User::query()
            ->whereHas('socialAccounts', static function ($query) use ($platform, $externalId): void {
                $query->where('provider', $platform->socialProvider())
                    ->where('provider_id', $externalId);
            })
            ->first();
    }

    public function bind(User $user, Platform $platform, string $externalId): bool
    {
        $column = $platform->column();
        $current = $user->{$column};

        if ($current !== null && $current !== '' && (string) $current === (string) $externalId) {
            return true; // уже привязан — ничего не меняем
        }

        if ($current !== null && $current !== '') {
            Log::warning('miniapp.bind_conflict', [
                'platform' => $platform->value,
                'user_id' => $user->id,
            ]);

            return false;
        }

        // Проверка конфликта ДО записи: fresh-миграции не дают unique-индекса
        // на users.telegram_id (см. 2026_02_11 + 2026_03_14, hasColumn-гарды),
        // поэтому единственная защита от «чужой id» — явный поиск.
        $owner = $this->findUser($platform, $externalId);
        if ($owner !== null && $owner->getKey() !== $user->getKey()) {
            Log::warning('miniapp.bind_conflict', [
                'platform' => $platform->value,
                'user_id' => $user->id,
            ]);

            return false;
        }

        $user->{$column} = $externalId;
        $user->save();

        Log::info('miniapp.bind', [
            'platform' => $platform->value,
            'user_id' => $user->id,
        ]);

        return true;
    }
}
