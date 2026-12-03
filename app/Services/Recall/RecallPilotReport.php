<?php

declare(strict_types=1);

namespace App\Services\Recall;

use App\Models\ActivityEvent;
use App\Models\RecallPrompt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * H8792 — the baseline report the confirmed pilot spec defines, computed from
 * rows, never hand-entered.
 *
 * Definitions are the spec's, verbatim in meaning:
 *
 *  - Saving   = distinct students who saved >= 1 word / distinct students who read
 *               the passage (a `recall.reader` open of the pilot pack).
 *  - Return   = distinct students who attempted the one-week check / distinct
 *               students who saved a word AND were due for the check.
 *  - Recall   = first answers that conveyed the passage meaning / first answers
 *               attempted.
 *
 * Each student counts once for saving and return; recall counts one first answer
 * per learner and prompt (the DB's unique key guarantees there is only one).
 * Unanswered due prompts are reported separately, not folded into a percentage.
 * A zero denominator yields a null percentage — the spec says report the counts
 * and leave the percentage undefined, so nothing here divides by zero or prints
 * a fake 0%.
 */
final class RecallPilotReport
{
    /**
     * @return array{
     *   course:string,
     *   generated_at:string,
     *   measures:list<array{key:string,label:string,numerator:int,denominator:int,percent:?float}>,
     *   counts:array{readers:int,savers:int,due_learners:int,returners:int},
     *   unanswered:int,
     *   prompts:int,
     *   answered:int,
     *   scored:int
     * }
     */
    public function forCourse(string $course, ?Carbon $now = null): array
    {
        $now ??= now();

        $readers = $this->distinctReaders($course);

        $prompts = RecallPrompt::query()->where('course', $course);

        $savers = (clone $prompts)->distinct()->count('user_id');

        $dueLearners = (clone $prompts)
            ->where('due_at', '<=', $now)
            ->distinct()
            ->count('user_id');

        $returners = (clone $prompts)
            ->whereNotNull('first_answered_at')
            ->distinct()
            ->count('user_id');

        $attempted = (clone $prompts)->whereNotNull('first_answered_at')->count();
        $correct = (clone $prompts)->where('score', RecallPrompt::SCORE_CORRECT)->count();
        $scored = (clone $prompts)->whereNotNull('score')->count();

        $unanswered = (clone $prompts)
            ->where('due_at', '<=', $now)
            ->whereNull('first_answered_at')
            ->count();

        $total = (clone $prompts)->count();

        return [
            'course' => $course,
            'generated_at' => $now->toIso8601String(),
            'measures' => [
                [
                    'key' => 'saving',
                    'label' => 'Сохранение: сохранили слово / прочитали отрывок',
                    'numerator' => $savers,
                    'denominator' => $readers,
                    'percent' => $this->percent($savers, $readers),
                ],
                [
                    'key' => 'return',
                    'label' => 'Возврат: пришли на проверку / были должны её пройти',
                    'numerator' => $returners,
                    'denominator' => $dueLearners,
                    'percent' => $this->percent($returners, $dueLearners),
                ],
                [
                    'key' => 'recall',
                    'label' => 'Понимание в контексте: зачтено / попыток (первые ответы)',
                    'numerator' => $correct,
                    'denominator' => $attempted,
                    'percent' => $this->percent($correct, $attempted),
                ],
            ],
            'counts' => [
                'readers' => $readers,
                'savers' => $savers,
                'due_learners' => $dueLearners,
                'returners' => $returners,
            ],
            'unanswered' => $unanswered,
            'prompts' => $total,
            'answered' => $attempted,
            'scored' => $scored,
        ];
    }

    /**
     * Distinct learners who read the passage.
     *
     * A `recall.reader` event is the normal signal, but a saver whose card predates
     * the pilot switch (or whose open event was lost) has demonstrably read the
     * passage too — so the denominator is the UNION of pack opens and savers. This
     * is what keeps «saving» from ever exceeding 100% through a pre-pilot card.
     */
    private function distinctReaders(string $course): int
    {
        $eventReaders = DB::table('activity_events')
            ->where('event_type', ActivityEvent::TYPE_RECALL_READER)
            ->where('event_data->course', $course)
            ->distinct()
            ->pluck('user_id')
            ->all();

        $savers = RecallPrompt::query()
            ->where('course', $course)
            ->distinct()
            ->pluck('user_id')
            ->all();

        return count(array_unique(array_merge($eventReaders, $savers)));
    }

    private function percent(int $numerator, int $denominator): ?float
    {
        if ($denominator <= 0) {
            return null;
        }

        return round($numerator * 100 / $denominator, 1);
    }
}
