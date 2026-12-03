<?php

declare(strict_types=1);

namespace Tests\Feature\RecallPilot;

use App\Models\ActivityEvent;
use App\Models\RecallPrompt;
use App\Models\User;
use App\Services\Recall\RecallPilotReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * H8792 — the baseline report's denominators, pinned to the confirmed spec.
 *
 * The cases that matter are the ones a naive percentage gets wrong:
 *  - a learner who opens the pack twice is ONE reader;
 *  - a learner with two answered prompts is ONE returning learner but TWO attempts;
 *  - learners who saved but are not yet due are OUT of the return denominator;
 *  - unanswered due prompts are reported separately, not silently dropped;
 *  - an empty course reports counts and a NULL percentage, never 0%.
 */
class RecallPilotReportTest extends TestCase
{
    use RefreshDatabase;

    private function read(User $user, string $course = 'nala-reading'): void
    {
        ActivityEvent::create([
            'user_id' => $user->id,
            'event_type' => ActivityEvent::TYPE_RECALL_READER,
            'event_data' => ['course' => $course, 'pack' => 'nala-12-4-7'],
            'created_at' => now(),
        ]);
    }

    private function prompt(
        User $user,
        string $course,
        int $savedDaysAgo,
        bool $answered = false,
        ?string $score = null,
        int $tokenIndex = 0,
    ): RecallPrompt {
        $savedAt = now()->subDays($savedDaysAgo);

        return RecallPrompt::create([
            'user_id' => $user->id,
            'course' => $course,
            'pack_slug' => 'nala-12-4-7',
            'sentence_index' => 0,
            'token_index' => $tokenIndex,
            'target_form' => 'lodhra',
            'target_lemma' => 'lodhra',
            'target_slp1' => 'loDra',
            'locus' => 'Nala, XII.4',
            'saved_at' => $savedAt,
            'due_at' => $savedAt->copy()->addDays(7),
            'first_answered_at' => $answered ? now() : null,
            'first_answer' => $answered ? 'дерево' : null,
            'score' => $score,
        ]);
    }

    /** @test */
    public function counts_learners_once_and_reports_unanswered_prompts_separately(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');

        $u1 = User::factory()->create();
        $u2 = User::factory()->create();
        $u3 = User::factory()->create();
        $u4 = User::factory()->create();

        // 4 distinct readers; u1 opened the pack twice.
        $this->read($u1);
        $this->read($u1);
        $this->read($u2);
        $this->read($u3);
        $this->read($u4);

        // u1 saved twice, answered both, one credited.
        $this->prompt($u1, 'nala-reading', 10, true, RecallPrompt::SCORE_CORRECT, 0);
        $this->prompt($u1, 'nala-reading', 9, true, RecallPrompt::SCORE_INCORRECT, 1);
        // u2 saved and is due, but never answered.
        $this->prompt($u2, 'nala-reading', 8, false, null, 0);
        // u3 saved yesterday — not due yet.
        $this->prompt($u3, 'nala-reading', 1, false, null, 0);

        $report = app(RecallPilotReport::class)->forCourse('nala-reading');
        $byKey = collect($report['measures'])->keyBy('key');

        $this->assertSame(3, $byKey['saving']['numerator']);   // u1,u2,u3
        $this->assertSame(4, $byKey['saving']['denominator']); // u1,u2,u3,u4
        $this->assertSame(75.0, $byKey['saving']['percent']);

        $this->assertSame(1, $byKey['return']['numerator']);   // u1 only
        $this->assertSame(2, $byKey['return']['denominator']); // u1,u2 due (u3 not yet)
        $this->assertSame(50.0, $byKey['return']['percent']);

        $this->assertSame(1, $byKey['recall']['numerator']);   // one credited
        $this->assertSame(2, $byKey['recall']['denominator']); // two first answers
        $this->assertSame(50.0, $byKey['recall']['percent']);

        $this->assertSame(1, $report['unanswered']); // u2's due prompt
        $this->assertSame(4, $report['prompts']);
        $this->assertSame(2, $report['answered']);
        $this->assertSame(2, $report['scored']);

        $this->assertSame(
            ['readers' => 4, 'savers' => 3, 'due_learners' => 2, 'returners' => 1],
            $report['counts'],
        );
    }

    /** @test */
    public function zero_denominators_report_counts_and_a_null_percentage_not_zero_percent(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');

        $report = app(RecallPilotReport::class)->forCourse('empty-course');

        foreach ($report['measures'] as $measure) {
            $this->assertSame(0, $measure['numerator'], $measure['key']);
            $this->assertSame(0, $measure['denominator'], $measure['key']);
            $this->assertNull($measure['percent'], $measure['key']);
        }

        $this->assertSame(0, $report['unanswered']);
        $this->assertSame(0, $report['prompts']);
    }

    /** @test */
    public function a_saver_without_a_reader_event_still_counts_as_a_reader(): void
    {
        Carbon::setTestNow('2026-12-20 12:00:00');

        $user = User::factory()->create();
        // The card predates the pilot switch (or its open event was lost).
        $this->prompt($user, 'nala-reading', 10);

        $report = app(RecallPilotReport::class)->forCourse('nala-reading');

        $this->assertSame(1, $report['counts']['readers']);
        $this->assertSame(1, $report['counts']['savers']);
        $this->assertSame(1, $report['measures'][0]['denominator']);
        $this->assertSame(100.0, $report['measures'][0]['percent']);
    }

    /** @test */
    public function users_from_another_course_never_enter_this_denominator(): void
    {
        $user = User::factory()->create();
        $this->read($user, 'other-course');

        $report = app(RecallPilotReport::class)->forCourse('nala-reading');

        $this->assertSame(0, $report['measures'][0]['denominator']);
        $this->assertNull($report['measures'][0]['percent']);
    }
}
