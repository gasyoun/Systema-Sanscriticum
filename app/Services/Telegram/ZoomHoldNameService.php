<?php

namespace App\Services\Telegram;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\ZoomHold;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ответ преподавателя на «как называется занятие?» (грамматические группы).
 *
 * n8n хранит исходный Zoom-вебхук в zoom_holds; свободный текст препода
 * становится lesson_name и перезапускает n8n — тогда название подставляется по
 * всей цепочке (YT/Rutube/урок/анонс). Возвращает true, если сообщение было
 * «проглочено» как название (чтобы другие обработчики не разбирали его как
 * команду).
 */
class ZoomHoldNameService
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

        $actor = app(TelegramCommandAcl::class)->resolve((int) $fromId);
        if ($actor === null || $actor['teacher'] === null) {
            return false;
        }

        $hold = ZoomHold::query()
            ->where('teacher_telegram_id', (string) $fromId)
            ->latest('id')
            ->first();

        if ($hold === null) {
            return false;
        }

        // Холд хранит Telegram id на момент вопроса. После смены преподавателя
        // курса прежний адресат больше не называет занятие.
        $course = Course::query()->find($hold->course_id);
        $teacherId = $actor['teacher']->id ?? null;
        if ($course === null || $teacherId === null || ! $course->isTaughtBy((int) $teacherId)) {
            return false;
        }

        $url = (string) config('services.n8n.zoom_webhook_url');
        if ($url === '') {
            Log::warning('ZoomHold: n8n zoom_webhook_url не задан — ре-триггер пропущен', [
                'teacher_telegram_id' => (string) $fromId,
            ]);

            return false;
        }

        $payload = $hold->raw_payload ?? [];
        $payload['lesson_name'] = $text;

        // Перезапуск n8n тем же вебхуком + lesson_name. Ответ нам не важен:
        // конвейер пойдёт асинхронно, результат — созданный урок.
        Http::connectTimeout(5)->timeout(20)->post($url, $payload);

        $hold->delete();

        Log::info('ZoomHold: ре-триггер n8n с названием преподавателя', [
            'meeting_id' => $hold->meeting_id,
            'course_id' => $hold->course_id,
            'teacher_telegram_id' => (string) $fromId,
        ]);

        SendZapisiBotMessageJob::dispatch(
            (string) $chatId,
            '✅ Название принято: <b>'.htmlspecialchars($text, ENT_QUOTES, 'UTF-8').'</b> — обрабатываю запись.',
        );

        return true;
    }
}
