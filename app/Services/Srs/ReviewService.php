<?php

declare(strict_types=1);

namespace App\Services\Srs;

use App\Models\PranaTransaction;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsReviewLog;
use App\Models\SrsReviewState;
use App\Models\User;
use App\Services\Prana\PranaService;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Мост между Eloquent-слоем SRS и чистым движком {@see Fsrs}. Строит очередь на
 * сегодня (просроченные + лимит новых) и применяет оценку карточки (обновляет
 * srs_review_states, пишет append-only строку в srs_review_logs).
 */
class ReviewService
{
    private Fsrs $fsrs;

    public function __construct(?Fsrs $fsrs = null)
    {
        $this->fsrs = $fsrs ?? new Fsrs(
            desiredRetention: (float) config('srs.desired_retention', 0.9),
            enableFuzzing: (bool) config('srs.fuzz', true),
        );
    }

    /**
     * Очередь карточек колоды для пользователя на «сейчас»: сперва просроченные
     * (по возрастанию due), затем новые в пределах дневного лимита.
     *
     * @return Collection<int, SrsCard>
     */
    public function queueFor(User $user, SrsDeck $deck, ?DateTimeImmutable $now = null): Collection
    {
        $now = $now ? Carbon::instance($now) : Carbon::now();

        $due = SrsCard::query()
            ->where('deck_id', $deck->id)
            ->whereHas('reviewStates', fn ($q) => $q
                ->where('user_id', $user->id)
                ->where('due', '<=', $now))
            ->with(['reviewStates' => fn ($q) => $q->where('user_id', $user->id)])
            ->get()
            ->sortBy(fn (SrsCard $c) => optional($c->reviewStates->first())->due)
            ->values();

        $remaining = max(0, $this->newPerDay($user, $deck) - $this->newSeenToday($user, $deck, $now));

        $knownWords = app(KnownWords::class);
        if ($remaining === 0) {
            return $knownWords->filterQueue($user, $due);
        }

        $newQuery = SrsCard::query()
            ->where('deck_id', $deck->id)
            ->whereDoesntHave('reviewStates', fn ($q) => $q->where('user_id', $user->id))
            ->orderBy('id');
        $new = (clone $newQuery)->limit($remaining)->get();
        $queue = $due->concat($new)->values();
        $filtered = $knownWords->filterQueue($user, $queue);

        if ($new->count() < $remaining || $filtered->count() === $queue->count()) {
            return $filtered;
        }

        // Fill only the slots removed from the initial new-card slice,
        // never the slots of skipped due cards.
        $remaining -= $filtered->whereIn('id', $new->modelKeys())->count();
        if ($remaining > 0) {
            $newQuery->where('id', '>', $new->last()->id)
                ->chunkById(100, static function (Collection $batch) use ($knownWords, $user, &$filtered, &$remaining): bool {
                    $eligible = $knownWords->filterQueue($user, $batch)->take($remaining);
                    $filtered = $filtered->concat($eligible);
                    $remaining -= $eligible->count();

                    return $remaining > 0;
                });
        }

        return $filtered->values();
    }

    /**
     * Memrise P2 «Difficult words»: cards in this deck where the user has
     * lapses &gt; 0, ordered by most lapses then earliest due. Bypasses the
     * new-per-day gate so a student can drill known-hard items on demand.
     *
     * @param  list<int>  $reviewedIds  Cards already graded in this round.
     * @return Collection<int, SrsCard>
     */
    public function queueDifficultFor(User $user, SrsDeck $deck, array $reviewedIds = []): Collection
    {
        return SrsCard::query()
            ->where('deck_id', $deck->id)
            ->whereIntegerNotInRaw('id', $reviewedIds)
            ->whereHas('reviewStates', fn ($q) => $q
                ->where('user_id', $user->id)
                ->where('lapses', '>', 0))
            ->with(['reviewStates' => fn ($q) => $q->where('user_id', $user->id)])
            ->get()
            ->sortBy(static function (SrsCard $card): array {
                $state = $card->reviewStates->first();

                return [-(int) $state?->lapses, $state?->due?->getTimestamp() ?? PHP_INT_MAX, $card->id];
            })
            ->values();
    }

    /**
     * Предпросмотр интервалов для каждой оценки (Again/Hard/Good/Easy) без записи:
     * сколько секунд до следующего показа, если сейчас нажать эту кнопку. Fuzz
     * выключен, чтобы подписи на кнопках были стабильными.
     *
     * @return array<int, int> ключ — Rating->value, значение — секунды до due
     */
    public function previewIntervals(User $user, SrsCard $card, ?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now');

        $state = SrsReviewState::firstOrNew([
            'user_id' => $user->id,
            'card_id' => $card->id,
        ]);
        $base = $this->toFsrsCard($state, $now);

        $preview = new Fsrs(
            desiredRetention: (float) config('srs.desired_retention', 0.9),
            enableFuzzing: false,
        );

        $out = [];
        foreach ([Rating::Again, Rating::Hard, Rating::Good, Rating::Easy] as $rating) {
            $result = $preview->reviewCard($base, $rating, $now);
            $out[$rating->value] = $result->due->getTimestamp() - $now->getTimestamp();
        }

        return $out;
    }

    /**
     * Применяет оценку карточки: пересчитывает FSRS-состояние, сохраняет его и
     * дописывает журнал. Возвращает обновлённое состояние.
     */
    public function grade(
        User $user,
        SrsCard $card,
        Rating $rating,
        ?int $elapsedMs = null,
        ?DateTimeImmutable $reviewedAt = null,
    ): SrsReviewState {
        $reviewedAt = $reviewedAt ?? new DateTimeImmutable('now');

        $state = SrsReviewState::firstOrNew([
            'user_id' => $user->id,
            'card_id' => $card->id,
        ]);

        $fsrsCard = $this->toFsrsCard($state, $reviewedAt);
        $wasReviewState = $fsrsCard->state === State::Review;

        $updated = $this->fsrs->reviewCard($fsrsCard, $rating, $reviewedAt);

        $state->stability = $updated->stability;
        $state->difficulty = $updated->difficulty;
        $state->due = $updated->due;
        $state->state = $updated->state->value;
        $state->step = $updated->step;
        $state->last_review = $updated->lastReview;
        $state->reps = ((int) ($state->reps ?? 0)) + 1;
        if ($rating === Rating::Again && $wasReviewState) {
            $state->lapses = ((int) ($state->lapses ?? 0)) + 1;
        }
        $scheduledDays = intdiv($updated->due->getTimestamp() - $reviewedAt->getTimestamp(), 86400);

        $log = new SrsReviewLog([
            'user_id' => $user->id,
            'card_id' => $card->id,
            'deck_id' => $card->deck_id,
            'rating' => $rating->value,
            'state' => $updated->state->value,
            'elapsed_ms' => $elapsedMs,
            'scheduled_days' => $scheduledDays,
            'stability_after' => $updated->stability,
            'difficulty_after' => $updated->difficulty,
            'reviewed_at' => $reviewedAt,
        ]);

        // A failed history write must not move this card out of the student's queue.
        DB::transaction(static function () use ($state, $log): void {
            if (! $state->save()) {
                throw new \RuntimeException('SRS review state write was cancelled.');
            }
            if (! $log->save()) {
                throw new \RuntimeException('SRS review history write was cancelled.');
            }
        });

        // H447 — flat XP on every graded review, wrong answers included
        // (deliberate, see config/prana.php 'srs_review'). Idempotent by
        // (user, 'srs_review', SrsReviewLog::class, $log->id) — a replay of
        // this exact log row (e.g. a retried request) never double-awards.
        // H5087 (remediation of H5046): дневной потолок КОЛИЧЕСТВА начислений
        // srs_review — каждый новый лог-ряд платит, но батчи/реплеи не фермят
        // прану бесконечно; состояние и журнал пишутся без ограничений.
        if ($this->srsReviewAwardLeftToday($user) > 0) {
            app(PranaService::class)->award($user, 'srs_review', $log);
        }

        return $state;
    }

    /**
     * H5087: сколько начислений srs_review пользователю ещё доступно сегодня
     * (prana.srs_review_daily_cap, 0/отрицательное = потолок снят).
     */
    private function srsReviewAwardLeftToday(User $user): int
    {
        $cap = (int) config('prana.srs_review_daily_cap', 120);
        if ($cap <= 0) {
            return PHP_INT_MAX;
        }

        $awardedToday = PranaTransaction::query()
            ->where('user_id', $user->id)
            ->where('reason', 'srs_review')
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        return max(0, $cap - $awardedToday);
    }

    private function toFsrsCard(SrsReviewState $state, DateTimeImmutable $now): FsrsCard
    {
        if (! $state->exists || $state->last_review === null) {
            return FsrsCard::fresh($now);
        }

        return new FsrsCard(
            state: State::from((int) $state->state),
            step: $state->step,
            stability: $state->stability,
            difficulty: $state->difficulty,
            due: $state->due?->toDateTimeImmutable(),
            lastReview: $state->last_review?->toDateTimeImmutable(),
        );
    }

    private function newPerDay(User $user, SrsDeck $deck): int
    {
        $subscriber = $deck->subscribers()->where('users.id', $user->id)->first();
        $perDay = $subscriber?->pivot?->new_per_day;

        return $perDay !== null ? (int) $perDay : (int) config('srs.new_per_day', 20);
    }

    private function newSeenToday(User $user, SrsDeck $deck, Carbon $now): int
    {
        $dayStart = $now->copy()->startOfDay();
        $nextDay = $dayStart->copy()->addDay();

        return SrsReviewState::query()
            ->where('user_id', $user->id)
            ->whereHas('card', fn ($q) => $q->where('deck_id', $deck->id))
            ->where('created_at', '>=', $dayStart)
            ->where('created_at', '<', $nextDay)
            ->count();
    }
}
