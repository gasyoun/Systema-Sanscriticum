<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\Group;
use App\Models\MarketingSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Кнопки подтверждения расписания (ScheduleConfirmService):
 *   schc:confirm:<groupId> — подтвердить и опубликовать в группу;
 *   schc:edit:<groupId>    — править (шпаргалка команд в личку);
 *   schd:<groupId>         — выбор группы в пикере (черновик этой группы).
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
        $isPick = str_starts_with($data, ScheduleConfirmService::CALLBACK_PICK);
        if (! $isConfirm && ! $isEdit && ! $isPick) {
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

        $prefix = $isConfirm
            ? ScheduleConfirmService::CALLBACK_CONFIRM
            : ($isEdit ? ScheduleConfirmService::CALLBACK_EDIT : ScheduleConfirmService::CALLBACK_PICK);
        $groupId = (int) substr($data, strlen($prefix));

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
        } elseif ($isEdit) {
            $service->decline($group, $actor);
            $this->answer($callbackId, 'Ок, правите');
        } else {
            $service->pick($group, $actor);
            $this->editMessage((string) $chatId, (int) $messageId, 'Черновик группы «'.$group->name.'» отправлен ниже.');
            $this->answer($callbackId, 'Выбрана: '.$group->name);
        }

        return true;
    }

    private function editMessage(string $chatId, int $messageId, string $text): void
    {
        $token = $this->botToken();
        if ($token === '') {
            return;
        }

        try {
            Http::connectTimeout(5)->timeout(15)->post("https://api.telegram.org/bot{$token}/editMessageText", [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('ScheduleConfirmCallback: editMessageText failed', ['error' => $exception->getMessage()]);
        }
    }

    private function botToken(): string
    {
        $zapisi = (string) (MarketingSetting::cached()?->zapisi_bot_token ?? '');
        if ($zapisi !== '') {
            return $zapisi;
        }

        return (string) (config('services.telegram.student_bot_token') ?: config('services.telegram.bot_token') ?: '');
    }

    private function answer(string $callbackId, ?string $text = null): void
    {
        if ($callbackId === '') {
            return;
        }

        $token = $this->botToken();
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
