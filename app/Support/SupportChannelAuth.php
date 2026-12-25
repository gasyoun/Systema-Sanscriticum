<?php

declare(strict_types=1);

namespace App\Support;

use App\Auth\GuestChatUser;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\Auth\TwoFactorService;

/**
 * Единственный источник правды авторизации приватного канала
 * `support.conversation.{id}` (H536). Вынесен из routes/channels.php, чтобы
 * тестироваться юнит-тестом в отрыве от запущенного Reverb-сервера.
 *
 * Три класса подписчиков:
 *  - гость (`GuestChatUser`): токен совпадает с `guest_token` треда;
 *  - студент (`User`): владелец треда (`user_id`);
 *  - оператор (`User` с ролью админа): слушает любой тред (Helpdesk, Phase 5),
 *    но только после второго фактора, когда он обязателен. Helpdesk живёт в
 *    панели, а `/broadcasting/auth` идёт мимо её middleware.
 */
final class SupportChannelAuth
{
    public static function canAccess(User|GuestChatUser|null $user, int $conversationId): bool
    {
        if ($user instanceof GuestChatUser) {
            return SupportConversation::query()
                ->whereKey($conversationId)
                ->where('guest_token', $user->getAuthIdentifier())
                ->exists();
        }

        if ($user instanceof User) {
            // Оператор поддержки (админ/супер-админ) слушает любой тред.
            if ($user->isAdminLike()) {
                return self::operatorPassedTwoFactor($user);
            }

            // Студент — только собственный тред.
            return SupportConversation::query()
                ->whereKey($conversationId)
                ->where('user_id', $user->id)
                ->exists();
        }

        return false;
    }

    private static function operatorPassedTwoFactor(User $user): bool
    {
        $twoFactor = app(TwoFactorService::class);
        if (! $twoFactor->requiredFor($user)) {
            return true;
        }

        $request = request();

        return $request->hasSession() && $twoFactor->passed($request, $user);
    }
}
