<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Jobs\SendZapisiBotMessageJob;
use Illuminate\Support\Facades\Log;

/**
 * Текстовая команда «правка расписания» / «изменить расписание».
 *
 * Работает и в чате группы, и в личке с ботом: преподаватель просит прислать
 * расписание на корректировку (например, после подтверждения нужно править
 * снова). Бот шлёт черновик в личку преподавателя (ScheduleConfirmService::draft
 * с force=true); в чате группы отвечает, куда ушёл черновик, в личке черновик
 * сам и есть ответ. Студенты и незнакомцы — беззвучно.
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

        $actor = app(TelegramCommandAcl::class)->resolve((int) $fromId);
        if ($actor === null) {
            return;
        }

        $group = app(TelegramGroupResolver::class)->resolve($message, $actor);
        if ($group === null || ! ScheduleConfirmService::pilotGroup($group) || ! ScheduleConfirmService::mayManage($group, $actor)) {
            return;
        }

        $service = app(ScheduleConfirmService::class);
        $sent = $service->draft($group, force: true);

        // В личке черновик сам и есть ответ; в чате группы — подтверждение ухода.
        if (str_starts_with((string) $chatId, '-')) {
            SendZapisiBotMessageJob::dispatch(
                (string) $chatId,
                $sent
                    ? 'Отправил расписание в личку — подтвердите или отредактируйте.'
                    : 'Расписание уже в личке; если оно не открылось — нажмите /start у бота.',
            );
        }

        Log::info('ScheduleDraftCommand: draft requested', [
            'group_id' => $group->id,
            'sent' => $sent,
            'role' => $actor['role'],
        ]);
    }
}
