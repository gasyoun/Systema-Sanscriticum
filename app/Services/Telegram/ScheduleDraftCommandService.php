<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Jobs\SendZapisiBotMessageJob;
use Illuminate\Support\Facades\Log;

/**
 * Текстовая команда «правка расписания» / «изменить расписание».
 *
 * Работает и в чате группы, и в личке с ботом: преподаватель просит прислать
 * расписание на корректировку. В чате группы бот шлёт черновик в личку и
 * отвечает, куда ушёл; в личке — если у преподавателя несколько пилот-групп,
 * сначала показывает кнопки выбора группы, затем черновик. Студенты и
 * незнакомцы — беззвучно.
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

        $service = app(ScheduleConfirmService::class);

        // Чат группы — обычный путь: группа по telegram_chat_id, черновик в личку.
        if (str_starts_with((string) $chatId, '-')) {
            $group = app(TelegramGroupResolver::class)->resolve($message, $actor);
            if ($group === null || ! ScheduleConfirmService::pilotGroup($group) || ! ScheduleConfirmService::mayManage($group, $actor)) {
                return;
            }

            $sent = $service->draft($group, force: true);
            SendZapisiBotMessageJob::dispatch(
                (string) $chatId,
                $sent
                    ? 'Отправил расписание в личку — подтвердите или отредактируйте.'
                    : 'Расписание уже в личке; если оно не открылось — нажмите /start у бота.',
            );

            return;
        }

        // Личка: одна пилот-группа — сразу черновик; несколько — выбор кнопками.
        $groups = $service->pilotGroupsForTeacher($actor['teacher']);

        if ($groups->isEmpty()) {
            // Нет своей пилот-группы (например, staff без teacher) — по контексту черновика.
            $ctx = app(TelegramGroupResolver::class)->resolve($message, $actor);
            if ($ctx !== null && ScheduleConfirmService::pilotGroup($ctx) && ScheduleConfirmService::mayManage($ctx, $actor)) {
                $service->draft($ctx, force: true);
            }

            return;
        }

        if ($groups->count() === 1) {
            $service->draft($groups->first(), force: true);

            return;
        }

        $service->sendGroupPicker((string) $chatId, $groups);
        Log::info('ScheduleDraftCommand: group picker shown', [
            'count' => $groups->count(),
            'role' => $actor['role'],
        ]);
    }
}
