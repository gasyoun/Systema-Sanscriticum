<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * H8792 — one «one-week recall in context» prompt: a word a student saved while
 * reading Nala XII.4–7, the sentence/token it came from, the first free-text
 * answer, and the teacher's passage-meaning score.
 *
 * Isolation is a property of every query in App\Services\Recall\RecallPilot: a
 * learner only ever reads rows WHERE user_id = their id. Nothing here is global.
 */
class RecallPrompt extends Model
{
    public const SCORE_CORRECT = 'correct';

    public const SCORE_INCORRECT = 'incorrect';

    protected $fillable = [
        'user_id',
        'course',
        'pack_slug',
        'sentence_index',
        'token_index',
        'target_form',
        'target_lemma',
        'target_slp1',
        'locus',
        'saved_at',
        'due_at',
        'first_answered_at',
        'first_answer',
        'score',
        'scored_by',
        'scored_at',
    ];

    protected $casts = [
        'sentence_index' => 'integer',
        'token_index' => 'integer',
        'saved_at' => 'datetime',
        'due_at' => 'datetime',
        'first_answered_at' => 'datetime',
        'scored_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scored_by');
    }

    /** The due boundary, inclusive: at exactly due_at the prompt is answerable. */
    public function isDue(?Carbon $at = null): bool
    {
        return $this->due_at !== null && $this->due_at->lte($at ?? now());
    }

    public function hasFirstAnswer(): bool
    {
        return $this->first_answered_at !== null;
    }

    /** @param  Builder<self>  $query */
    public function scopeDue(Builder $query, ?Carbon $at = null): Builder
    {
        return $query->where('due_at', '<=', $at ?? now());
    }

    /** @param  Builder<self>  $query */
    public function scopeAnswered(Builder $query): Builder
    {
        return $query->whereNotNull('first_answered_at');
    }
}
