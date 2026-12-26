<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarAttempt;
use App\Models\GrammarExercise;
use App\Models\GrammarExerciseVersion;
use App\Models\GrammarLabEntitlement;
use App\Models\GrammarMastery;
use App\Models\SrsReviewState;
use App\Services\GrammarLab\ExercisePublisher;
use App\Services\GrammarLab\ExerciseRollback;
use App\Services\GrammarLab\GrammarMasteryProjector;
use App\Services\GrammarLab\GrammarRecommender;
use App\Services\Srs\AnswerMatcher;
use App\Services\Srs\CardFace;
use App\Services\Srs\Rating;
use App\Services\Srs\ReviewService;
use App\Support\GrammarLabSrsDeck;
use DateTimeImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

class GrammarLabLearningLoopTest extends GrammarLabTestCase
{
    public function test_import_publishes_deterministic_and_blocks_interpretive(): void
    {
        $report = $this->importFixture();
        $this->assertSame(2, $report['exercises']);
        $this->assertSame(1, $report['published_exercises']);
        $this->assertGreaterThanOrEqual(1, $report['sample_size']);

        $published = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->first();
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $published->status);
        $this->assertTrue($published->in_review_sample);

        $interp = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:type-vs-class-essay')->first();
        $this->assertSame(GrammarExercise::STATUS_APPROVAL_REQUIRED, $interp->status);
        $this->assertContains('interpretive_needs_approval', $interp->validation_errors ?? []);
        $this->assertFileExists($report['sample_path']);
        $manifest = json_decode((string) file_get_contents($report['sample_path']), true);
        $this->assertSame(0.2, $manifest['sample_fraction']);
        $this->assertContains('ex:grammar-lab:ablaut-grades', $manifest['exercise_ids']);
    }

    public function test_kill_switch_blocks_new_auto_publish(): void
    {
        config(['grammar_lab.publication.auto_publish' => false]);
        $this->importFixture();
        $row = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->first();
        $this->assertSame(GrammarExercise::STATUS_IMPORTED, $row->status);
        $this->assertContains('auto_publish_killed', $row->validation_errors ?? []);
    }

    public function test_rollback_restores_prior_version_and_keeps_attempts(): void
    {
        $this->importFixture();
        $publisher = app(ExercisePublisher::class);
        $first = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->first();

        $user = $this->entitledStudent();
        app(GrammarMasteryProjector::class)->record($user, $first, 'guṇa');
        $this->assertSame(1, GrammarAttempt::query()->count());

        $updated = $first->payload;
        $updated['prompt_ru'] = 'Какая ступень у kartum? (версия 2)';
        $updated['answer'] = 'vṛddhi';
        $updated['answer_normalized'] = 'vṛddhi';
        $updated['choices'] = ['нулевая', 'guṇa', 'vṛddhi'];
        $updated['distractors'] = ['нулевая', 'guṇa'];
        $second = $publisher->ingest($updated);
        $this->assertSame(2, (int) $second->version_n);
        $this->assertSame('vṛddhi', $second->payload['answer']);

        $rolled = app(ExerciseRollback::class)->rollback($second, 'fixture_reject');
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $rolled->status);
        $this->assertSame('guṇa', $rolled->payload['answer']);
        $this->assertSame(1, GrammarAttempt::query()->count());
        $this->assertSame(1, GrammarAttempt::query()->where('content_hash', $first->content_hash)->count());
    }

    public function test_corrected_revision_after_rollback_gets_a_new_version_and_undo_returns_to_the_restored_revision(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->enableLab();
        $this->importFixture();
        $publisher = app(ExercisePublisher::class);
        $first = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->firstOrFail();
        $user = $this->entitledStudent();
        $practice = '/dvaram/grammar-lab/t/ablaut-grades/practice';
        $this->actingAs($user)->post($practice, ['answer' => 'guṇa'])->assertOk()->assertSee('Верно');
        $initialAttempt = GrammarAttempt::query()->sole()->getAttributes();
        $initialMastery = GrammarMastery::query()->sole()->getAttributes();

        $secondPayload = array_replace($first->payload, ['prompt_ru' => 'Учебное задание: редакция для проверки']);
        $second = $publisher->ingest($secondPayload);
        $this->assertSame(2, (int) $second->version_n);
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $second->status);
        $this->artisan('grammar-lab:review', ['exercise_id' => $first->exercise_id, 'decision' => 'reject', '--note' => 'synthetic review'])
            ->assertExitCode(0);
        $this->assertSame($first->content_hash, $first->fresh()->content_hash);
        $this->assertSame(1, (int) $first->fresh()->version_n);

        $thirdPayload = array_replace($first->payload, ['prompt_ru' => 'Учебное задание: исправленная редакция']);
        $third = $publisher->ingest($thirdPayload);
        $this->assertSame(3, (int) $third->version_n);
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $third->status);
        $this->assertSame($first->content_hash, $third->previous_content_hash);
        $this->assertSame(3, (int) $publisher->ingest($thirdPayload)->version_n);
        $versions = GrammarExerciseVersion::query()->where('grammar_exercise_id', $first->id)->orderBy('version_n')->get();
        $this->assertSame([1, 2, 3], $versions->pluck('version_n')->map(fn ($n) => (int) $n)->all());
        $this->assertSame([$first->content_hash, $second->content_hash, $third->content_hash], $versions->pluck('content_hash')->all());
        $this->assertSame([$first->payload, $secondPayload, $thirdPayload], $versions->pluck('payload')->all());
        $this->actingAs($user)->get($practice)->assertOk()->assertSee($thirdPayload['prompt_ru']);

        // The rejected v2 still has its own historical snapshot. Undoing v3
        // must return to the v1 which was actually active before the edit.
        $this->artisan('grammar-lab:rollback', ['exercise_id' => $first->exercise_id])->assertExitCode(0);
        $this->assertSame($first->content_hash, $first->fresh()->content_hash);
        $this->actingAs($user)->get($practice)->assertOk()->assertSee($first->payload['prompt_ru'])->assertDontSee($secondPayload['prompt_ru']);
        $this->assertSame($initialAttempt, GrammarAttempt::query()->sole()->getAttributes());
        $this->assertSame($initialMastery, GrammarMastery::query()->sole()->getAttributes());
        $this->assertCount(3, $first->versions()->get());
    }

    public function test_rollback_skips_a_revision_that_never_passed_publication(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->enableLab();
        $this->importFixture();
        $publisher = app(ExercisePublisher::class);
        $first = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->firstOrFail();
        $invalid = array_replace($first->payload, [
            'prompt_ru' => 'Учебное задание: незавершённая редакция',
            'choices' => ['нулевая', 'vṛddhi'],
        ]);
        $second = $publisher->ingest($invalid);
        $this->assertSame(GrammarExercise::STATUS_REJECTED, $second->status);
        $this->assertContains('answer_not_in_choices', $second->validation_errors);
        $this->assertSame(GrammarExercise::STATUS_IMPORTED, $second->versions()->where('version_n', 2)->sole()->status);

        $third = $publisher->ingest(array_replace($first->payload, ['prompt_ru' => 'Учебное задание: проверенная редакция']));
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $third->status);
        $this->artisan('grammar-lab:rollback', ['exercise_id' => $first->exercise_id])->assertExitCode(0);
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $first->fresh()->status);
        $this->assertSame($first->content_hash, $first->fresh()->content_hash);
        $this->actingAs($this->entitledStudent())->get('/dvaram/grammar-lab/t/ablaut-grades/practice')
            ->assertOk()->assertSee($first->payload['prompt_ru'])->assertDontSee($invalid['prompt_ru']);
        $this->assertCount(3, $first->versions()->get());
    }

    public function test_rollback_with_no_previously_published_revision_hides_the_exercise(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->enableLab();
        config(['grammar_lab.publication.auto_publish' => false]);
        $this->importFixture();
        $first = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->firstOrFail();
        $this->assertSame(GrammarExercise::STATUS_IMPORTED, $first->status);
        config(['grammar_lab.publication.auto_publish' => true]);
        $second = app(ExercisePublisher::class)->ingest(array_replace($first->payload, ['prompt_ru' => 'Учебное задание: первая опубликованная редакция']));
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $second->status);
        $this->artisan('grammar-lab:rollback', ['exercise_id' => $first->exercise_id])->assertExitCode(0);
        $this->assertSame(GrammarExercise::STATUS_KILLED, $first->fresh()->status);
        $this->assertCount(2, $first->versions()->get());
    }

    public function test_mastery_does_not_write_fsrs_state(): void
    {
        $this->importFixture();
        $exercise = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->first();
        $user = $this->entitledStudent();
        $projector = app(GrammarMasteryProjector::class);
        $projector->record($user, $exercise, 'нулевая');
        $this->assertSame(GrammarMastery::LEARNING, $projector->for($user, $exercise->topic_id)->state);
        $projector->record($user, $exercise, 'guṇa');
        $this->assertSame(GrammarMastery::LEARNING, $projector->for($user, $exercise->topic_id)->state);
        $projector->record($user, $exercise, 'guṇa');
        $this->assertSame(GrammarMastery::MASTERED, $projector->for($user, $exercise->topic_id)->state);
        $this->assertSame(0, SrsReviewState::query()->count());
    }

    public function test_srs_projection_reuses_review_service(): void
    {
        $this->importFixture();
        $exercise = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->first();
        $user = $this->entitledStudent();
        $card = GrammarLabSrsDeck::addExercise($user, $exercise);
        $this->assertSame(0, SrsReviewState::query()->count());

        $review = app(ReviewService::class);
        $now = new DateTimeImmutable('2026-08-13T12:00:00+00:00');
        $review->grade($user, $card, Rating::Good, null, $now);
        $this->assertSame(1, SrsReviewState::query()->where('user_id', $user->id)->where('card_id', $card->id)->count());
        $again = GrammarLabSrsDeck::addExercise($user, $exercise);
        $this->assertSame($card->id, $again->id);
        $this->assertSame(1, SrsReviewState::query()->count());
    }

    public function test_recommender_is_deterministic(): void
    {
        $this->importFixture();
        $user = $this->entitledStudent();
        $rec = app(GrammarRecommender::class);
        $a = $rec->next($user);
        $b = $rec->next($user);
        $this->assertNotNull($a);
        $this->assertSame($a, $b);
        $this->assertSame('next_band', $a['rule']);

        $exercise = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->first();
        app(GrammarMasteryProjector::class)->record($user, $exercise, 'нулевая');
        $weak = $rec->next($user);
        $this->assertSame('weakness', $weak['rule']);
        $this->assertSame($weak, $rec->next($user));
        $this->assertStringContainsString('Слабое место', $weak['reason']);
    }

    public function test_practice_routes_use_same_entitlement(): void
    {
        $this->enableLab();
        $this->importFixture();

        $this->actingAs($this->student())
            ->get('/dvaram/grammar-lab/t/ablaut-grades/practice')
            ->assertForbidden()
            ->assertDontSee('Какая ступень у kartum?', false);

        $user = $this->entitledStudent();
        $this->actingAs($user)
            ->get('/dvaram/grammar-lab/t/ablaut-grades/practice')
            ->assertOk()
            ->assertSee('Какая ступень у kartum?');

        $this->actingAs($user)
            ->post('/dvaram/grammar-lab/t/ablaut-grades/practice', ['answer' => 'guṇa'])
            ->assertOk()
            ->assertSee('Верно')
            ->assertSee('Дальше');

        $this->actingAs($user)
            ->post('/dvaram/grammar-lab/t/ablaut-grades/srs')
            ->assertRedirect();
        $this->assertSame(1, GrammarLabSrsDeck::deckFor($user)->cards()->count());
    }

    public function test_mastery_state_is_localized_on_topic_and_practice_pages(): void
    {
        $this->enableLab();
        $this->importFixture();
        $exercise = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->firstOrFail();
        $user = $this->entitledStudent();

        foreach ([
            GrammarMastery::UNSEEN => 'Не изучено',
            GrammarMastery::LEARNING => 'В процессе',
            GrammarMastery::MASTERED => 'Освоено',
        ] as $state => $label) {
            GrammarMastery::query()->updateOrCreate([
                'user_id' => $user->id,
                'topic_id' => $exercise->topic_id,
            ], ['state' => $state]);
            foreach (['/dvaram/grammar-lab/t/ablaut-grades', '/dvaram/grammar-lab/t/ablaut-grades/practice'] as $url) {
                $this->actingAs($user)->get($url)
                    ->assertOk()
                    ->assertSee('Освоение: '.$label)
                    ->assertDontSee('Освоение: '.$state);
            }
            $this->assertDatabaseHas('grammar_mastery', ['user_id' => $user->id, 'topic_id' => $exercise->topic_id, 'state' => $state]);
        }
        $this->assertDatabaseCount('grammar_attempts', 0);
    }

    public function test_interpretive_cannot_be_forced_visible_without_approval(): void
    {
        $this->importFixture();
        $row = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:type-vs-class-essay')->first();
        $row->status = GrammarExercise::STATUS_PUBLISHED;
        $row->save();
        $gated = app(ExercisePublisher::class)->applyGates($row->fresh());
        $this->assertSame(GrammarExercise::STATUS_APPROVAL_REQUIRED, $gated->status);

        $this->enableLab();
        $user = $this->entitledStudent();
        $this->actingAs($user)
            ->get('/dvaram/grammar-lab/t/ablaut-grades')
            ->assertOk()
            ->assertSee('Практика');
        $this->actingAs($user)
            ->get('/dvaram/grammar-lab/t/ablaut-grades/practice')
            ->assertOk()
            ->assertSee('Какая ступень у kartum?')
            ->assertDontSee('Почему тип I нельзя');
    }

    public function test_grammar_lab_card_has_a_visible_prompt_and_typed_answer(): void
    {
        $this->importFixture();
        $exercise = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->firstOrFail();
        $card = GrammarLabSrsDeck::addExercise($this->entitledStudent(), $exercise);

        $this->assertSame('Какая ступень у kartum?', CardFace::prompt($card));
        $this->assertSame('guṇa', CardFace::answer($card));
        $this->assertSame(AnswerMatcher::EXACT, (new AnswerMatcher)->match($card, 'guṇa'));
    }

    private function entitledStudent()
    {
        $user = $this->student();
        GrammarLabEntitlement::query()->create([
            'user_id' => $user->id,
            'grant_kind' => 'pilot',
        ]);

        return $user;
    }
}
