<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarAttempt;
use App\Models\GrammarLabEntitlement;
use App\Models\GrammarMastery;
use App\Models\SrsReviewState;
use Illuminate\Support\Facades\Event;
use RuntimeException;

class GrammarAttemptAtomicityTest extends GrammarLabTestCase
{
    private function practiceUrl(): string
    {
        $this->enableLab();
        config(['grammar_lab.mastery.correct_to_master' => 2]);
        $this->importFixture();
        $user = $this->student();
        GrammarLabEntitlement::query()->create([
            'user_id' => $user->id,
            'grant_kind' => 'pilot',
        ]);
        $this->actingAs($user);

        return '/dvaram/grammar-lab/t/ablaut-grades/practice';
    }

    private function failNextMasterySave(string $url, string $answer): void
    {
        $fail = true;
        Event::listen('eloquent.saving: '.GrammarMastery::class, function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('Synthetic failure saving grammar mastery');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->post($url, ['answer' => $answer]);
            $this->fail('The failed mastery write must not give successful exercise feedback.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic failure saving grammar mastery', $exception->getMessage());
        } finally {
            $fail = false;
        }
    }

    public function test_retry_after_a_failed_first_attempt_records_one_answer_and_one_mastery_update(): void
    {
        $url = $this->practiceUrl();
        $this->failNextMasterySave($url, 'guṇa');

        $this->assertDatabaseCount('grammar_attempts', 0);
        $this->assertDatabaseCount('grammar_mastery', 0);

        $this->post($url, ['answer' => 'guṇa'])->assertOk()->assertSee('Верно');
        $this->assertDatabaseCount('grammar_attempts', 1);
        $this->assertDatabaseHas('grammar_mastery', [
            'attempt_count' => 1,
            'correct_count' => 1,
            'correct_streak' => 1,
            'state' => GrammarMastery::LEARNING,
        ]);
        $this->assertSame(0, SrsReviewState::query()->count());
    }

    public function test_retry_after_a_failed_later_attempt_keeps_prior_history_and_counts_consistent(): void
    {
        $url = $this->practiceUrl();
        $this->post($url, ['answer' => 'guṇa'])->assertOk()->assertSee('Освоение: В процессе');
        $original = GrammarAttempt::query()->sole()->getAttributes();

        $this->failNextMasterySave($url, 'guṇa');

        $this->post($url, ['answer' => 'guṇa'])->assertOk()->assertSee('Освоение: Освоено');
        $this->assertDatabaseCount('grammar_attempts', 2);
        $this->assertSame($original, GrammarAttempt::query()->findOrFail($original['id'])->getAttributes());
        $this->assertDatabaseHas('grammar_mastery', [
            'attempt_count' => 2,
            'correct_count' => 2,
            'correct_streak' => 2,
            'state' => GrammarMastery::MASTERED,
        ]);
    }
}
