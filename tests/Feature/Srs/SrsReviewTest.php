<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Http\Controllers\SrsController;
use App\Livewire\SrsReview;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\SrsReviewState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class SrsReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['srs.enabled' => true]);
    }

    private function makeSystemDeck(bool $withCard = true): SrsDeck
    {
        $noteType = SrsNoteType::create([
            'key' => 'sanskrit_basic',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['devanagari', 'iast', 'cyrillic', 'translation'],
        ]);

        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Санскрит — ядро',
            'slug' => 'sanskrit-core',
            'language' => 'sa',
            'visibility' => 'system',
        ]);

        if ($withCard) {
            SrsCard::create([
                'deck_id' => $deck->id,
                'direction' => 'front_back',
                'fields' => [
                    'devanagari' => 'सत्य',
                    'iast' => 'satya',
                    'cyrillic' => 'сатья',
                    'translation' => 'истина',
                ],
            ]);
        }

        return $deck;
    }

    public function test_review_flow_reveal_then_grade_persists(): void
    {
        $user = User::factory()->create();
        $this->makeSystemDeck();

        Livewire::actingAs($user)->test(SrsReview::class)
            ->assertSet('revealed', false)
            ->assertSee('सत्य')          // лицо карточки — деванагари
            ->call('reveal')
            ->assertSet('revealed', true)
            ->assertSee('истина')        // ответ — перевод
            ->call('grade', 3)           // «Хорошо»
            ->assertSet('revealed', false);

        $this->assertDatabaseHas('srs_review_states', ['user_id' => $user->id]);
        $this->assertDatabaseHas('srs_review_logs', [
            'user_id' => $user->id,
            'rating' => 3,
        ]);
    }

    public function test_empty_state_when_deck_has_no_cards(): void
    {
        $user = User::factory()->create();
        $this->makeSystemDeck(withCard: false);

        Livewire::actingAs($user)->test(SrsReview::class)
            ->assertSee('В этой колоде пока нет карточек')
            ->assertDontSee('На сегодня все')
            ->assertDontSee('Следующее запланированное повторение');
    }

    public function test_completed_deck_shows_nearest_scheduled_review_for_this_user(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 20)->setTime(9, 0));
        $user = User::factory()->create();
        $deck = $this->makeSystemDeck();
        $firstCard = $deck->cards()->firstOrFail();
        $secondCard = $deck->cards()->create([
            'direction' => 'front_back',
            'fields' => ['iast' => 'dharma', 'translation' => 'порядок'],
        ]);
        $otherDeck = $deck->replicate(['slug']);
        $otherDeck->slug = 'other-deck';
        $otherDeck->save();
        $otherDeckCard = $otherDeck->cards()->create([
            'direction' => 'front_back',
            'fields' => ['iast' => 'artha', 'translation' => 'смысл'],
        ]);

        foreach ([
            [$user, $firstCard, now()->addDays(3)],
            [$user, $secondCard, now()->addDay()],
            [User::factory()->create(), $secondCard, now()->addHour()],
            [$user, $otherDeckCard, now()->addMinutes(30)],
        ] as [$owner, $card, $due]) {
            SrsReviewState::create(['user_id' => $owner->id, 'card_id' => $card->id, 'due' => $due]);
        }

        Livewire::actingAs($user)->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertSee('На сегодня все')
            ->assertSee('Следующее запланированное повторение')
            ->assertSee('21.12.2026, 09:00')
            ->assertDontSee('В этой колоде пока нет карточек')
            ->assertDontSee('20.12.2026, 09:30')
            ->assertDontSee('20.12.2026, 10:00')
            ->assertDontSee('23.12.2026, 09:00');
    }

    public function test_nonempty_deck_with_no_scheduled_review_does_not_guess_a_date(): void
    {
        config(['srs.new_per_day' => 0]);
        $user = User::factory()->create();
        $this->makeSystemDeck();

        Livewire::actingAs($user)->test(SrsReview::class)
            ->assertSee('На сегодня все')
            ->assertDontSee('В этой колоде пока нет карточек')
            ->assertDontSee('Следующее запланированное повторение');
    }

    public function test_review_renders_audio_and_image_when_media_published(): void
    {
        $user = User::factory()->create();
        $noteType = SrsNoteType::create([
            'key' => 'anki_TESTMEDIA',
            'name' => 'Anki media',
            'language' => 'hi',
            'fields' => ['devanagari', 'iast', 'translation', 'audio', 'image'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Hindi media deck',
            'slug' => 'anki-TESTMEDIA-level-1',
            'language' => 'hi',
            'visibility' => 'system',
        ]);

        Storage::fake('public');
        Storage::disk('public')->put('srs/anki_TESTMEDIA/clip.mp3', 'audio');
        Storage::disk('public')->put('srs/anki_TESTMEDIA/pic.jpg', 'img');

        SrsCard::create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => [
                'devanagari' => 'हफ्ता',
                'iast' => 'hafTaa',
                'translation' => 'week',
                'audio' => 'srs/anki_TESTMEDIA/clip.mp3',
                'image' => 'srs/anki_TESTMEDIA/pic.jpg',
            ],
        ]);

        Livewire::actingAs($user)->test(SrsReview::class)
            ->assertSee('हफ्ता')
            ->assertSee('hafTaa')
            ->assertSee('clip.mp3')
            ->assertSeeHtml('controls')
            ->call('reveal')
            ->assertSee('week')
            ->assertSee('pic.jpg')
            ->assertSeeHtml('<img');
    }

    public function test_review_page_aborts_when_flag_disabled(): void
    {
        config(['srs.enabled' => false]);

        $this->expectException(NotFoundHttpException::class);

        (new SrsController)->review('sanskrit-core');
    }

    public function test_component_gated_when_flag_disabled(): void
    {
        config(['srs.enabled' => false]);
        $user = User::factory()->create();

        // Livewire перехватывает abort(404) в mount и отдаёт статус 404, а не бросает.
        Livewire::actingAs($user)->test(SrsReview::class)->assertStatus(404);
    }
}
