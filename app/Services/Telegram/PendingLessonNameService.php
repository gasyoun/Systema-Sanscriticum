<?php

namespace App\Services\Telegram;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\PendingZoomLesson;
use App\Services\ZoomLessonStore;
use Illuminate\Support\Facades\Log;

/**
 * Ответ преподавателя на «как называется занятие?» (грамматические группы).
 *
 * n8n сложил готовый урок в pending_zoom_lessons (ссылки уже залиты), а сюда
 * приходит свободный текст препода — он становится title урока. Возвращает
 * true, если сообщение было «проглочено» как название (чтобы другие обработчики
 * не разбирали его как команду).
 */
class PendingLessonNameService
{
    public function handle(array $message): bool
    {
        $chatId = $message['chat']['id'] ?? null;
        $fromId = $message['from']['id'] ?? null;
        $text = isset($message['text']) ? trim((string) $message['text']) : '';

        // Только личка (positive chat id) и только текстовое сообщение.
        if (! is_numeric($chatId) || (int) $chatId <= 0) {
            return false;
        }
        if (! is_numeric($fromId) || $text === '') {
            return false;
        }

        $pending = PendingZoomLesson::query()
            ->where('teacher_telegram_id', (string) $fromId)
            ->latest('id')
            ->first();

        if ($pending === null) {
            return false;
        }

        $store = app(ZoomLessonStore::class);
        ['lesson' => $lesson] = $store->store([
            'course_id' => $pending->course_id,
            'group_id' => $pending->group_id,
            'lesson_date' => $pending->lesson_date?->toDateString() ?? now()->toDateString(),
            'block_number' => $pending->block_number,
            'youtube_url' => $pending->youtube_url,
            'rutube_url' => $pending->rutube_url,
            'duration_seconds' => $pending->duration_seconds,
            'topic' => $pending->topic,
        ], $text);

        $pending->delete();

        Log::info('PendingZoomLesson: урок создан по ответу преподавателя', [
            'lesson_id' => $lesson->id,
            'course_id' => $pending->course_id,
            'teacher_telegram_id' => (string) $fromId,
        ]);

        SendZapisiBotMessageJob::dispatch(
            (string) $chatId,
            '✅ Урок сохранён: <b>'.htmlspecialchars($text, ENT_QUOTES, 'UTF-8')."</b>\n".$pending->lesson_date?->format('d.m.Y'),
        );

        return true;
    }
}
