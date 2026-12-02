<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\Group;
use App\Models\MarketingSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Кнопки черновика расписания (ScheduleConfirmService):
 *   schc:confirm:<groupId> — подтвердить и опубликовать в группу;
 *   schc:edit:<groupId>    — править (шпаргалка команд в личку).
 *
 * Тап валиден только для преподавателя группы либо staff (H4253-правило);
 * чужой тап — видимая всплывшка и ничего не меняет.
 */
final class ScheduleConfirmCallbackService
{
    public function handle(array $callback): bool
    {
        $data = (string) ($callback['data'] ?? '');
        $isConfirm = str_starts_with($data, ScheduleConfirmService::CALLBACK_CONFIRM);
        $isEdit = str_starts_with($data, ScheduleConfirmService::CALLBACK_EDIT);
        if (! $isConfirm && ! $isEdit) {
            return false;
        }

        $callbackId = (string) ($callback['id'] ?? '');
        $fromId = $callback['from']['id'] ?? null;
        $chatId = $callback['message']['chat']['id'] ?? null;
        $messageId = $callback['message']['message_id'] ?? null;

        if (! is_numeric($fromId) || ! is_numeric($chatId) || ! is_numeric($messageId)) {
            $this->answer($callbackId);

            return true;
        }

        $groupId = (int) substr($data, $isConfirm
            ? strlen(ScheduleConfirmService::CALLBACK_CONFIRM)
            : strlen(ScheduleConfirmService::CALLBACK_EDIT));

        $group = Group::query()->find($groupId);
        if ($group === null) {
            $this->answer($callbackId, 'Группа не найдена.');

            return true;
        }

        $actor = app(TelegramCommandAcl::class)->resolve((int) $fromId);
        if ($actor === null) {
            $this->answer($callbackId, 'Недостаточно прав.');

            return true;
        }

        $service = app(ScheduleConfirmService::class);

        if ($isConfirm) {
            $service->confirm($group, $actor);
            $this->answer($callbackId, 'Подтверждено');
        } else {
            $service->decline($group, $actor);
            $this->answer($callbackId, 'Ок, правите');
        }

        return true;
    }

    private function answer(string $callbackId, ?string $text = null): void
    {
        if ($callbackId === '') {
            return;
        }

        $token = (string) (MarketingSetting::cached()?->zapisi_bot_token ?? '');
        if ($token === '') {
            $token = (string) (config('services.telegram.student_bot_token') ?: config('services.telegram.bot_token') ?: '');
        }
        if ($token === '') {
            return;
        }

        $payload = ['callback_query_id' => $callbackId];
        if ($text !== null) {
            $payload['text'] = $text;
            $payload['show_alert'] = false;
        }

        try {
            Http::connectTimeout(5)->timeout(15)->post("https://api.telegram.org/bot{$token}/answerCallbackQuery", $payload);
        } catch (\Throwable $exception) {
            Log::warning('ScheduleConfirmCallback: answerCallbackQuery failed', ['error' => $exception->getMessage()]);
        }
    }
}
