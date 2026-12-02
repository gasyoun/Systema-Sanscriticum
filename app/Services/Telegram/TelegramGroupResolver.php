<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\Group;
use App\Models\ScheduleConfirmation;
use App\Models\Teacher;
use App\Models\User;

/**
 * Целевая группа для команды расписания по сообщению.
 *
 * В чате группы — обычный путь: group.telegram_chat_id. В личке с ботом
 * (positive chat id = id пользователя) группу определяем по контексту:
 * сначала группа последнего черновика расписания, отправленного в эту личку
 * (ScheduleConfirmation.draft_chat_id), затем — единственная группа
 * преподавателя. Null — группу определить нельзя (молча игнорируем).
 *
 * Зачем: преподаватель правит расписание прямо в личке с ботом, не прыгая
 * обратно в чат группы (MG 02-12-2026).
 *
 * @param  array<string, mixed>  $message
 * @param  array{user: User, role: string, teacher: ?Teacher}|null  $actor
 */
final class TelegramGroupResolver
{
    public function resolve(array $message, ?array $actor): ?Group
    {
        $chatId = (string) ($message['chat']['id'] ?? '');
        if ($chatId === '') {
            return null;
        }

        // Чат группы (id отрицательный) — группа по telegram_chat_id.
        if (str_starts_with($chatId, '-')) {
            return Group::query()->where('telegram_chat_id', $chatId)->first();
        }

        // Личка с ботом: группа последнего черновика, ушедшего в эту личку.
        $draft = ScheduleConfirmation::query()
            ->where('draft_chat_id', $chatId)
            ->latest('id')
            ->first();
        if ($draft !== null && $draft->group_id !== null) {
            return $draft->group;
        }

        // Фолбэк: единственная группа преподавателя.
        if ($actor !== null && $actor['teacher'] !== null) {
            $groups = Group::ledBy($actor['teacher']->id)->get();
            if ($groups->count() === 1) {
                return $groups->first();
            }
        }

        return null;
    }
}
