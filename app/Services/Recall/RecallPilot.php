<?php

declare(strict_types=1);

namespace App\Services\Recall;

use App\Models\RecallPrompt;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * H8792 — the ONE definition of the one-week «recall in context» pilot's rules.
 *
 * Four rules live here and nowhere else:
 *
 *  1. Schedule: a prompt exists only for a word that ACTUALLY entered the
 *     student's SRS deck (the caller runs both writes in one transaction), one
 *     prompt per (user, pack, sentence, token).
 *  2. Due boundary: due_at = saved_at + config('recall_pilot.due_days'), and the
 *     comparison is INCLUSIVE (`<=`). Before that instant the prompt is visible
 *     as «upcoming» but cannot be answered.
 *  3. First answer is immutable: a retry POST returns the stored answer instead
 *     of overwriting it, so "first answers attempted" in the baseline cannot be
 *     inflated by refreshing the form.
 *  4. Isolation: every learner method takes the acting user and scopes by
 *     user_id; no method here returns another learner's row to a learner.
 *
 * Scoring is a teacher action and is deliberately separate from the answer
 * write: a teacher may correct a score, never the learner's text.
 */
final class RecallPilot
{
    public const STORED = 'stored';

    public const ALREADY_ANSWERED = 'already_answered';

    public const NOT_DUE = 'not_due';

    /** True when this cohort-course key runs the recall pilot at all. */
    public static function enabledFor(string $course): bool
    {
        $courses = config('recall_pilot.courses', []);

        return is_array($courses) && in_array($course, $courses, true);
    }

    /** @return list<string> */
    public static function configuredCourses(): array
    {
        $courses = config('recall_pilot.courses', []);

        return is_array($courses) ? array_values(array_filter($courses, 'is_string')) : [];
    }

    public static function dueDays(): int
    {
        $days = (int) config('recall_pilot.due_days', 7);

        return $days > 0 ? $days : 7;
    }

    /**
     * Create (or return) the prompt for one saved word.
     *
     * @param  array{form?:string,lemma?:string,slp1?:string}  $token
     */
    public function schedule(
        User $user,
        string $course,
        array $pack,
        int $sentenceIndex,
        int $tokenIndex,
        array $token,
        ?Carbon $savedAt = null,
    ): RecallPrompt {
        $savedAt ??= now();

        return RecallPrompt::firstOrCreate(
            [
                'user_id' => $user->id,
                'pack_slug' => (string) ($pack['slug'] ?? ''),
                'sentence_index' => $sentenceIndex,
                'token_index' => $tokenIndex,
            ],
            [
                'course' => $course,
                'target_form' => (string) ($token['form'] ?? ''),
                'target_lemma' => (string) ($token['lemma'] ?? ''),
                'target_slp1' => (string) ($token['slp1'] ?? ''),
                'locus' => (string) ($pack['sentences'][$sentenceIndex]['locus'] ?? ''),
                'saved_at' => $savedAt,
                'due_at' => $savedAt->copy()->addDays(self::dueDays()),
            ],
        );
    }

    /**
     * Prompts answerable RIGHT NOW and not yet answered, oldest save first.
     *
     * @return Collection<int,RecallPrompt>
     */
    public function dueFor(User $user, string $course, ?Carbon $now = null): Collection
    {
        return RecallPrompt::query()
            ->where('user_id', $user->id)
            ->where('course', $course)
            ->whereNull('first_answered_at')
            ->due($now)
            ->orderBy('due_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Prompts whose week has not elapsed yet — shown with their date, no form.
     *
     * @return Collection<int,RecallPrompt>
     */
    public function upcomingFor(User $user, string $course, ?Carbon $now = null): Collection
    {
        return RecallPrompt::query()
            ->where('user_id', $user->id)
            ->where('course', $course)
            ->where('due_at', '>', $now ?? now())
            ->orderBy('due_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Prompts the learner already answered — first answer only, newest first.
     *
     * @return Collection<int,RecallPrompt>
     */
    public function answeredFor(User $user, string $course, int $limit = 20): Collection
    {
        return RecallPrompt::query()
            ->where('user_id', $user->id)
            ->where('course', $course)
            ->answered()
            ->orderByDesc('first_answered_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Write the first answer, or explain why not. Never overwrites an answer.
     *
     * Returns self::STORED | self::ALREADY_ANSWERED | self::NOT_DUE.
     */
    public function submitFirstAnswer(
        User $user,
        RecallPrompt $prompt,
        string $answer,
        ?Carbon $answeredAt = null,
    ): string {
        $answeredAt ??= now();

        return DB::transaction(function () use ($user, $prompt, $answer, $answeredAt): string {
            /** @var RecallPrompt $locked */
            $locked = RecallPrompt::query()->whereKey($prompt->id)->lockForUpdate()->firstOrFail();

            // Isolation: a stale id from another learner's session is a miss, not
            // an edit. The controller turns this into a 404.
            if ((int) $locked->user_id !== (int) $user->id) {
                throw new InvalidArgumentException('Recall prompt does not belong to this learner.');
            }

            if ($locked->hasFirstAnswer()) {
                return self::ALREADY_ANSWERED;
            }

            if (! $locked->isDue($answeredAt)) {
                return self::NOT_DUE;
            }

            $locked->first_answer = trim($answer);
            $locked->first_answered_at = $answeredAt;
            $locked->save();

            return self::STORED;
        });
    }

    /**
     * Teacher scores the passage meaning. Only an answered prompt is scorable;
     * a later score replaces an earlier one (the learner's text never changes).
     */
    public function score(User $teacher, RecallPrompt $prompt, string $verdict, ?Carbon $scoredAt = null): bool
    {
        if (! in_array($verdict, [RecallPrompt::SCORE_CORRECT, RecallPrompt::SCORE_INCORRECT], true)) {
            return false;
        }

        if (! $prompt->hasFirstAnswer()) {
            return false;
        }

        $prompt->score = $verdict;
        $prompt->scored_by = $teacher->id;
        $prompt->scored_at = $scoredAt ?? now();
        $prompt->save();

        return true;
    }

    /**
     * Teacher queue: answers awaiting a score, then already-scored ones for
     * correction. Scoped to one course; no cross-course leakage.
     *
     * @return array{unscored:Collection<int,RecallPrompt>,scored:Collection<int,RecallPrompt>}
     */
    public function reviewQueue(string $course): array
    {
        $base = RecallPrompt::query()
            ->where('course', $course)
            ->whereNotNull('first_answered_at');

        return [
            'unscored' => (clone $base)
                ->whereNull('score')
                ->orderBy('first_answered_at')
                ->orderBy('id')
                ->get(),
            'scored' => (clone $base)
                ->whereNotNull('score')
                ->orderByDesc('scored_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ];
    }
}
