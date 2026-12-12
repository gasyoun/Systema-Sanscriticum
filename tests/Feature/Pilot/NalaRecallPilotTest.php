<?php

declare(strict_types=1);

namespace Tests\Feature\Pilot;

use App\Livewire\SrsReview;
use App\Models\Course;
use App\Models\Payment;
use App\Models\SrsCard;
use App\Models\SrsReviewState;
use App\Models\User;
use App\Services\Srs\AnswerMatcher;
use App\Services\Srs\CardFace;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * H8792 — Nala recall pilot, one-week loop, on the REAL four-verse pack.
 *
 * The unit under test is the loop the pilot promises, not a mock of it:
 *
 *   1. an ENTITLED learner opens the Nalopākhyāna course pack (nala-1, the vendored
 *      H2165 freeze — real kosha data, never a fixture invented here);
 *   2. taps a token and saves it to their own private deck — the POST carries POSITIONS
 *      only, the sentence/lemma/gloss are read server-side;
 *   3. the card keeps the ORIGINAL sentence and the tapped surface form;
 *   4. seven days later the card is still in the due queue and the review face renders
 *      that sentence with the target marked (data-recall-context);
 *   5. the first answer is FREE TEXT: the card exposes form -> gloss through the
 *      existing CardFace keys, so the existing typing matcher accepts it (no new matcher);
 *   6. isolation holds: a non-payer reaches neither the pack nor the save route.
 *
 * Deliberately NOT covered here (recorded as residuals on the handoff, never silently
 * skipped): the teacher's passage-meaning score, and the aggregate pilot report over
 * four real synthetic learners — both need a teacher surface this handoff does not own.
 */
class NalaRecallPilotTest extends TestCase
{
    use RefreshDatabase;

    private const COURSE = 'nalopakhyana';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        config(['srs.enabled' => true]);
        config(['cohort_courses.'.self::COURSE.'.enabled' => true]);
        $course = Course::factory()->create(['slug' => self::COURSE]);
        config(['cohort_courses.'.self::COURSE.'.course_slug' => $course->slug]);
    }

    private function entitledLearner(): User
    {
        $course = Course::where('slug', self::COURSE)->firstOrFail();
        $user = User::factory()->create();
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 9990,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        return $user->fresh();
    }

    /**
     * First sentence of nala-1 that carries at least one lemmatized token.
     *
     * @return array{0:int,1:int,2:array<string,mixed>,3:array<string,mixed>}
     */
    private function firstSavablePosition(): array
    {
        $pack = json_decode((string) file_get_contents(resource_path('data/nala_subhashita/nala-1.json')), true);
        foreach ($pack['sentences'] as $si => $sentence) {
            foreach ($sentence['tokens'] as $ti => $token) {
                if (trim((string) ($token['lemma'] ?? '')) !== '') {
                    return [$si, $ti, $sentence, $token];
                }
            }
        }

        $this->fail('nala-1 has no lemmatized token — the pack contract changed');
    }

    /** @test */
    public function entitled_learner_saves_a_word_and_the_card_keeps_its_sentence(): void
    {
        $user = $this->entitledLearner();
        [$si, $ti, $sentence, $token] = $this->firstSavablePosition();

        $this->actingAs($user)
            ->get('/dvaram/reading/kurs/'.self::COURSE.'/nala-1')
            ->assertOk()
            ->assertSee('в колоду');

        $this->actingAs($user)
            ->post('/dvaram/reading/kurs/'.self::COURSE.'/nala-1/srs', ['sentence' => $si, 'token' => $ti])
            ->assertSessionHas('reading_srs_status', 'added');

        $card = SrsCard::query()->firstOrFail();
        $this->assertSame($sentence['text'], $card->fields['sentence']);
        $this->assertSame($token['form'], $card->fields['target']);
    }

    /** @test */
    public function a_saved_word_is_due_after_seven_days_and_still_shows_its_sentence_marked(): void
    {
        $user = $this->entitledLearner();
        [$si, $ti, $sentence, $token] = $this->firstSavablePosition();

        $this->actingAs($user)->post('/dvaram/reading/kurs/'.self::COURSE.'/nala-1/srs', [
            'sentence' => $si,
            'token' => $ti,
        ])->assertSessionHas('reading_srs_status', 'added');

        $this->travel(7)->days();

        Livewire::actingAs($user)
            ->test(SrsReview::class, ['slug' => StartChteniyaSrsDeck::DECK_SLUG])
            ->assertSet('isGuest', false)
            ->assertSee('data-recall-context', false)
            ->assertSee('<mark', false)
            ->assertSee($token['form']);
    }

    /** @test */
    public function the_first_answer_is_free_text_and_the_existing_matcher_accepts_it(): void
    {
        $user = $this->entitledLearner();
        [$si, $ti, $sentence, $token] = $this->firstSavablePosition();

        $this->actingAs($user)->post('/dvaram/reading/kurs/'.self::COURSE.'/nala-1/srs', [
            'sentence' => $si,
            'token' => $ti,
        ]);

        $card = SrsCard::query()->firstOrFail();

        // The review face is not blank any more: the pack's own keys are the prompt/answer.
        $this->assertSame($token['form'], CardFace::prompt($card));
        $gloss = (string) CardFace::answer($card);
        $this->assertNotSame('', $gloss);

        // Free-text first answer through the EXISTING matcher (no new matcher, no LLM).
        $this->assertSame(AnswerMatcher::EXACT, app(AnswerMatcher::class)->match($card, $gloss));
        $this->assertSame(AnswerMatcher::MISS, app(AnswerMatcher::class)->match($card, 'совершенно другой ответ'));
    }

    /** @test */
    public function a_non_payer_neither_reads_the_pack_nor_saves_a_word(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/dvaram/reading/kurs/'.self::COURSE.'/nala-1')
            ->assertNotFound();

        $this->actingAs($user)
            ->post('/dvaram/reading/kurs/'.self::COURSE.'/nala-1/srs', ['sentence' => 0, 'token' => 0])
            ->assertNotFound();

        $this->assertDatabaseCount('srs_cards', 0);
        $this->assertSame(0, SrsReviewState::query()->count());
    }
}
