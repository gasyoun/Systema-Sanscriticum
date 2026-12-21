<?php

namespace App\Services;

use App\Models\Lesson;
use Illuminate\Support\Carbon;

/**
 * Единая точка создания/обновления урока из Zoom-записи.
 *
 * Используется и обычным POST /api/lessons/from-zoom (название из n8n), и
 * отложенным сценарием «преподаватель назвал занятие» (название из ответа
 * препода). Идемпотентность — по (course_id, group_id, lesson_date).
 */
class ZoomLessonStore
{
    public function __construct(private readonly VideoLinkNormalizer $links) {}

    /**
     * @param  array<string, mixed>  $data  course_id/group_id/lesson_date/block_number/
     *                                      youtube_url/rutube_url/topic/duration_*
     * @return array{lesson: Lesson, created: bool}
     */
    public function store(array $data, string $title): array
    {
        $youtube = $this->links->youtube($data['youtube_url'] ?? null);
        $rutube = $this->links->rutube($data['rutube_url'] ?? null);

        $durationSeconds = $data['duration_seconds']
            ?? (isset($data['duration_minutes']) ? $data['duration_minutes'] * 60 : null);

        $lessonDate = Carbon::parse($data['lesson_date'])->toDateString();
        $groupId = $data['group_id'] ?? null;

        // where('group_id', null) Eloquent трактует как IS NULL — для курсов,
        // разнесённых на 2 группы, ключ идемпотентности включает group_id.
        $lesson = Lesson::query()
            ->where('course_id', $data['course_id'])
            ->where('group_id', $groupId)
            ->whereDate('lesson_date', $lessonDate)
            ->first();

        $wasCreated = $lesson === null;
        $lesson ??= new Lesson([
            'course_id' => $data['course_id'],
            'group_id' => $groupId,
            'lesson_date' => $lessonDate,
        ]);

        $lesson->fill([
            'title' => $title,
            'topic' => $data['topic'] ?? null,
            'block_number' => $data['block_number'] ?? 1,
            'youtube_url' => $youtube,
            'rutube_url' => $rutube,
            'duration_seconds' => $durationSeconds,
            'is_published' => true,
            'is_free' => false,
        ])->save();

        return ['lesson' => $lesson, 'created' => $wasCreated];
    }
}
