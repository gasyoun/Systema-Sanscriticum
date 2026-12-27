<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\Lesson;

/**
 * H3206 — one list of agent-derived Hindi drills for the teacher cabinet.
 *
 * Live from transcripts + attachments (YouTube nova-3 included). Students
 * never hit this class. No PII.
 */
final class HindiAgentDrillReview
{
    public function __construct(
        private readonly HindiTranscriptDrills $transcript,
        private readonly HindiAttachmentDrills $attachments,
        private readonly ProgrammeShellGraph $graph,
    ) {}

    /**
     * @return list<array{
     *     lesson_id: int,
     *     course_id: int,
     *     course: string,
     *     slug: string,
     *     lesson: string,
     *     source: string,
     *     items: list<array{id: string, type: string, prompt: string, answer: string, lemma: string}>
     * }>
     */
    public function lessons(): array
    {
        $courses = $this->graph->orderedShells('hindi');
        $user = auth()->user();
        // Админ видит весь список. Редактор лекций без роли teacher — тоже.
        // Любой другой вошедший видит упражнения только своих хинди-курсов.
        $seesEveryHindiCourse = $user?->isAdminLike()
            || ((bool) $user?->is_lecture_editor && ! $user->isTeacher());
        if ($user !== null && ! $seesEveryHindiCourse) {
            $taughtIds = Course::query()
                ->forTeacher($user->teacher_id)
                ->whereIn('id', $courses->pluck('id'))
                ->pluck('id')
                ->all();
            $courses = $courses
                ->filter(fn (Course $course): bool => in_array($course->id, $taughtIds, true))
                ->values();
        }
        $courses = $courses->keyBy('id');
        if ($courses->isEmpty()) {
            return [];
        }

        $lessons = Lesson::query()
            ->whereIntegerInRaw('course_id', $courses->keys()->all())
            ->orderBy('course_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->select(['id', 'course_id', 'title', 'sort_order', 'transcript_file', 'attachments', 'homework_attachments'])
            ->cursor();

        $out = [];
        foreach ($lessons as $lesson) {
            $transcript = $this->transcript->itemsWithSourceFor($lesson, true);
            $tItems = $transcript['items'];
            $aItems = $this->attachments->itemsFor($lesson);
            if ($tItems === [] && $aItems === []) {
                continue;
            }
            $source = $transcript['source'];
            if ($source === '') {
                $source = $tItems !== [] ? 'zoom-or-n8n' : 'attachment';
            }
            $course = $courses[$lesson->course_id];
            $out[$course->id][] = [
                'lesson_id' => (int) $lesson->id,
                'course_id' => (int) $course->id,
                'course' => (string) $course->title,
                'slug' => (string) $course->slug,
                'lesson' => (string) $lesson->title,
                'source' => $source,
                'items' => array_map(
                    static fn (array $i): array => [
                        'id' => (string) ($i['id'] ?? ''),
                        'type' => (string) ($i['type'] ?? ''),
                        'prompt' => (string) ($i['prompt'] ?? ''),
                        'answer' => (string) ($i['answer'] ?? ''),
                        'lemma' => (string) ($i['lemma'] ?? ''),
                    ],
                    array_merge($tItems, $aItems),
                ),
            ];
        }

        // SQL groups lessons by course ID; the review follows the programme chain.
        return $courses->keys()->flatMap(static fn (int $id): array => $out[$id] ?? [])->all();
    }
}
