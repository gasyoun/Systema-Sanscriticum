<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\TagLessonMaterialJob;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\PendingZoomLesson;
use App\Models\User;
use App\Services\VideoLinkNormalizer;
use App\Services\ZoomLessonStore;
use App\Support\TranscriptParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class LessonController extends Controller
{
    public function sync(Request $request)
    {
        if ($unauthorized = $this->guard($request)) {
            return $unauthorized;
        }

        $courses = $request->validate([
            '*.id' => 'required|integer',
            '*.title' => 'required|string|max:255',
            // Группа курса (для курсов, разнесённых на 2 потока). Необязательна:
            // несплитнутый курс шлёт без неё → group_id = NULL (видно всем группам).
            '*.group_id' => 'nullable|integer|exists:groups,id',
            '*.videoLinks' => 'nullable|array',
            '*.rutubeLinks' => 'nullable|array',
            '*.lessonTopics' => 'nullable|array',
            '*.flashCards' => 'nullable|array',
        ]);

        foreach ($courses as $course) {
            $courseId = $course['id'];
            $title = $course['title'];
            $groupId = $course['group_id'] ?? null;

            $dates = array_unique(array_merge(
                array_keys($course['videoLinks'] ?? []),
                array_keys($course['lessonTopics'] ?? [])
            ));

            foreach ($dates as $date) {
                // Ключ включает group_id: иначе уроки двух групп на одну дату
                // одного курса затирали бы друг друга. Eloquent корректно
                // матчит group_id = NULL через IS NULL.
                Lesson::updateOrCreate(
                    ['course_id' => $courseId, 'group_id' => $groupId, 'lesson_date' => $date],
                    [
                        'title' => $title,
                        'video_url' => $course['videoLinks'][$date] ?? null,
                        'rutube_url' => $course['rutubeLinks'][$date] ?? null,
                        'topic' => $course['lessonTopics'][$date] ?? null,
                        'flash_cards' => $course['flashCards'][$date] ?? null,
                    ]
                );
            }
        }

        return response()->json(['status' => 'success', 'message' => 'Database synchronized']);
    }

    /**
     * Создание одиночного урока из n8n-сценария обработки записи Zoom.
     * Идемпотентно по (course_id, lesson_date): повторный прогон того же
     * исполнения (та же Zoom start_time) обновляет запись, а не плодит дубль.
     */
    public function storeFromZoom(Request $request, VideoLinkNormalizer $links)
    {
        if ($unauthorized = $this->guard($request)) {
            return $unauthorized;
        }

        $data = $request->validate([
            'course_id' => 'required|integer|exists:courses,id',
            'group_id' => 'nullable|integer|exists:groups,id',
            'title' => 'required|string|max:255',
            'lesson_date' => 'required|date',
            'block_number' => 'nullable|integer|min:1',
            'youtube_url' => 'nullable|string',
            'rutube_url' => 'nullable|string',
            'topic' => 'nullable|string',
            // Длительность в секундах. Сценарий отдаёт минуты — конвертируем ниже.
            'duration_seconds' => 'nullable|integer|min:0',
            'duration_minutes' => 'nullable|integer|min:0',
        ]);

        ['lesson' => $lesson, 'created' => $wasCreated] = app(ZoomLessonStore::class)->store($data, $data['title']);

        Log::info('Lesson from Zoom: урок сохранён', [
            'lesson_id' => $lesson->id,
            'course_id' => $lesson->course_id,
            'created' => $wasCreated,
        ]);

        return response()->json([
            'status' => 'success',
            'lesson_id' => $lesson->id,
            'created' => $wasCreated,
        ]);
    }

    /**
     * Резолв telegram_id преподавателя курса для n8n-сценария «ZOOM + АДМИНКА».
     *
     * Для грамматических групп воркфлоу перед созданием урока спрашивает у
     * преподавателя название занятия в личке (бот «Почтальон» @zapisi_ORSbot).
     * Личный chat_id препода в Google-таблицах не хранится (там только чат
     * группы), поэтому он выводится здесь: course.teacher_id →
     * users.teacher_id → telegram_id.
     */
    public function teacherChat(Request $request)
    {
        if ($unauthorized = $this->guard($request)) {
            return $unauthorized;
        }

        $data = $request->validate([
            'course_id' => 'required|integer|exists:courses,id',
        ]);

        $course = Course::find((int) $data['course_id']);
        $telegramId = null;

        if ($course !== null && $course->teacher_id !== null) {
            $telegramId = User::query()
                ->where('teacher_id', $course->teacher_id)
                ->whereNotNull('telegram_id')
                ->value('telegram_id');
        }

        // chat_id — строка во всех точках отправки; null остаётся null.
        return response()->json(['telegram_id' => $telegramId !== null ? (string) $telegramId : null]);
    }

    /**
     * Отложенное создание урока (грамматические группы): n8n уже залил запись
     * на YT/Rutube, но название урока преподаватель назовёт в личке. Здесь
     * сохраняем контекст; сам Lesson создаётся по ответу препода в
     * Telegram-webhook (PendingLessonNameService).
     */
    public function storeFromZoomPending(Request $request)
    {
        if ($unauthorized = $this->guard($request)) {
            return $unauthorized;
        }

        $data = $request->validate([
            'course_id' => 'required|integer|exists:courses,id',
            'group_id' => 'nullable|integer|exists:groups,id',
            'lesson_date' => 'required|date',
            'block_number' => 'nullable|integer|min:1',
            'youtube_url' => 'nullable|string',
            'rutube_url' => 'nullable|string',
            'topic' => 'nullable|string',
            'duration_seconds' => 'nullable|integer|min:0',
            'duration_minutes' => 'nullable|integer|min:0',
            'teacher_telegram_id' => 'required|string',
        ]);

        $durationSeconds = $data['duration_seconds']
            ?? (isset($data['duration_minutes']) ? $data['duration_minutes'] * 60 : null);

        $pending = PendingZoomLesson::create([
            'course_id' => $data['course_id'],
            'group_id' => $data['group_id'] ?? null,
            'block_number' => $data['block_number'] ?? 1,
            'lesson_date' => Carbon::parse($data['lesson_date'])->toDateString(),
            'youtube_url' => $data['youtube_url'] ?? null,
            'rutube_url' => $data['rutube_url'] ?? null,
            'duration_seconds' => $durationSeconds,
            'topic' => $data['topic'] ?? null,
            'teacher_telegram_id' => (string) $data['teacher_telegram_id'],
        ]);

        return response()->json([
            'status' => 'success',
            'pending_id' => $pending->id,
        ]);
    }

    /**
     * Приём расшифровки Deepgram из того же n8n-сценария обработки записи.
     *
     * Транскрипт с таймкодами — единственный источник границ для нарезки клипов
     * (`ClipSpanPlanner` читает только `lesson.transcript_file`). До появления
     * этой ручки Deepgram-ответ оседал в Google Drive и в субтитрах Rutube, а в
     * LMS не попадал: на проде transcript_file был пуст у всех 1666 уроков, и
     * «Нарезать лекцию» гарантированно давала пустой список спанов.
     *
     * Тело — сырой ответ Deepgram (или обёртка n8n): формат разбирает
     * TranscriptParser, он же кэширует по mtime, поэтому перезаливка сама
     * инвалидирует кэш плеера и лендинга.
     */
    public function storeTranscript(Request $request, Lesson $lesson)
    {
        if ($unauthorized = $this->guard($request)) {
            return $unauthorized;
        }

        $payload = $request->input('transcript', $request->all());

        if (! is_array($payload) || TranscriptParser::wordsFrom($payload) === []) {
            // Молча сохранить пустышку хуже, чем отказать: урок выглядел бы
            // готовым к нарезке, а спанов бы не было.
            Log::warning('Lesson transcript: в теле нет слов Deepgram', [
                'lesson_id' => $lesson->id,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'no Deepgram words in payload (results.channels[0].alternatives[0].words)',
            ], 422);
        }

        // H3308: стенограмма платного урока — не для статической раздачи /storage.
        // Пишем на приватный диск; студентам её отдаёт гейт-роут
        // student.lesson.transcript с той же цепочкой доступа, что у плеера.
        $path = 'transcripts/lesson-'.$lesson->id.'.json';
        Storage::disk('local')->put($path, json_encode($payload, JSON_UNESCAPED_UNICODE));

        // quiet=1 — привязать стенограмму БЕЗ событий модели. Массовая заливка
        // (конвейер scripts/transcribe_lessons.py, сотни уроков разом) иначе
        // разбудит LessonObserver: при включённых content_from_lectures и
        // clip_marketing каждый урок уедет в нарезку клипов в ВК и в черновики
        // статей/FAQ. Одиночная загрузка из n8n по-прежнему идёт с событиями.
        $quiet = $request->boolean('quiet');
        $lesson->forceFill(['transcript_file' => $path]);
        $quiet ? $lesson->saveQuietly() : $lesson->save();

        $sentences = TranscriptParser::sentencesFromStoredFile($path);

        // Авторазметка материала для material_count-вех сертификатов — в очередь,
        // чтобы разбор стенограммы не задерживал ответ n8n.
        TagLessonMaterialJob::dispatch($lesson->id);

        Log::info('Lesson transcript: сохранён', [
            'lesson_id' => $lesson->id,
            'sentences' => count($sentences),
            'quiet' => $quiet,
        ]);

        return response()->json([
            'status' => 'success',
            'lesson_id' => $lesson->id,
            'transcript_file' => $path,
            'sentences' => count($sentences),
            'quiet' => $quiet,
        ]);
    }

    /**
     * Fail-closed авторизация по общему секрету LESSON_SYNC_SECRET.
     * Возвращает 401-ответ при отказе либо null, если доступ разрешён.
     */
    private function guard(Request $request): ?JsonResponse
    {
        $secret = config('services.lesson_sync.secret');

        if (empty($secret) || ! hash_equals($secret, (string) $request->header('X-Secret-Key'))) {
            Log::warning('Lesson sync: неавторизованный доступ', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return null;
    }
}
