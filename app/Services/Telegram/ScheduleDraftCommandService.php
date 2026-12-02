<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Group;
use Illuminate\Support\Facades\Log;

/**
 * Текстовая команда в чате группы: «правка расписания» / «изменить расписание».
 *
 * Преподаватель просит прислать расписание в личку на корректировку (например,
 * после того как уже подтвердил, но нужно снова править). Бот шлёт черновик в
 * DM преподавателя (ScheduleConfirmService::draft с force=true) и отвечает в
 * группе, куда ушёл черновик. Студенты и незнакомцы — беззвучно.
 */
final class ScheduleDraftCommandService
{
    private const PATTERN = '/^(?:правка(?: расписания)?|изменить расписание|расписание на правку)[.!]?$/u';

    public static function matches(array $message): bool
    {
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) ($message['text'] ?? ''))));

        return $text !== '' && preg_match(self::PATTERN, $text) === 1;
    }

    public function handle(array $message): void
    {
        if (! self::matches($message)) {
            return;
        }

        $chatId = $message['chat']['id'] ?? null;
        $fromId = $message['from']['id'] ?? null;
        if (! is_numeric($chatId) || ! is_numeric($fromId)) {
            return;
        }

        $group = Group::query()->where('telegram_chat_id', (string) $chatId)->first();
        if ($group === null || ! ScheduleConfirmService::pilotGroup($group)) {
            return;
        }

        $actor = app(TelegramCommandAcl::class)->resolve((int) $fromId);
        if ($actor === null || ! ScheduleConfirmService::mayManage($group, $actor)) {
            return;
        }

        $service = app(ScheduleConfirmService::class);
        $sent = $service->draft($group, force: true);

        SendZapisiBotMessageJob::dispatch(
            (string) $chatId,
            $sent
                ? 'Отправил расписание в личку — подтвердите или отредактируйте.'
                : 'Расписание уже в личке; если оно не открылось — нажмите /start у бота.',
        );

        Log::info('ScheduleDraftCommand: draft requested', [
            'group_id' => $group->id,
            'sent' => $sent,
            'role' => $actor['role'],
        ]);
    }
}
