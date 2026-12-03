<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * H8792 — one recall prompt per SAVED word, plus the learner's first free-text
 * answer and the teacher's passage-meaning score.
 *
 * The row is created when a word is actually collected into the existing SRS
 * deck, never on page view: "saver" in the baseline report means a student whose
 * card exists. The unique key is (user, pack, sentence, token) — one prompt per
 * saved word instance — and it is ALSO the retry guard: a double-submitted save
 * cannot create a second prompt.
 *
 * `due_at` is the whole due boundary: saved_at + config('recall_pilot.due_days').
 * The first answer is immutable (first_answered_at + first_answer); retries read
 * it back instead of overwriting. `score` is filled by a teacher later and is the
 * only field a second write may change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recall_prompts', function (Blueprint $table): void {
            $table->id();

            // Isolation: every learner-facing query is scoped by this column.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('course', 64);
            $table->string('pack_slug', 64);
            $table->unsignedInteger('sentence_index');
            $table->unsignedInteger('token_index');

            // Snapshot of the saved word as the reader showed it. Positions remain
            // the source of truth for rendering; these are for the teacher's queue
            // and for a report that must not depend on re-reading the feed.
            $table->string('target_form', 128);
            $table->string('target_lemma', 128);
            $table->string('target_slp1', 128);
            $table->string('locus', 128);

            $table->timestamp('saved_at');
            $table->timestamp('due_at');

            $table->timestamp('first_answered_at')->nullable();
            $table->text('first_answer')->nullable();

            // correct | incorrect — teacher-scored passage meaning.
            $table->string('score', 16)->nullable();
            $table->foreignId('scored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('scored_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['user_id', 'pack_slug', 'sentence_index', 'token_index'],
                'recall_prompts_word_unique',
            );
            $table->index(['course', 'due_at'], 'recall_prompts_course_due');
            $table->index(['course', 'first_answered_at'], 'recall_prompts_course_answered');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recall_prompts');
    }
};
