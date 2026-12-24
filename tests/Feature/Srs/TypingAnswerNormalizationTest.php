<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsReview;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Services\Srs\Rating;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TypingAnswerNormalizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_correct_answer_with_unicode_spaces_and_punctuation_grades_good(): void
    {
        config(['srs.enabled' => true]);
        $user = User::factory()->create();
        $note = SrsNoteType::create([
            'key' => 'normalize_fixture', 'name' => 'Fixture', 'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $note->id, 'name' => 'Fixture', 'slug' => 'normalize-fixture',
            'language' => 'sa', 'visibility' => 'system',
        ]);
        $card = SrsCard::create([
            'deck_id' => $deck->id, 'direction' => 'front_back',
            'fields' => ['iast' => 'deva', 'translation' => 'бог'],
        ]);

        Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'typing'])
            ->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertSet('mode', 'typing')
            ->set('typedAnswer', "(\u{00A0}БОГ\u{00A0})")
            ->call('submitTyping');

        $this->assertDatabaseHas('srs_review_logs', [
            'user_id' => $user->id, 'card_id' => $card->id, 'rating' => Rating::Good->value,
        ]);
    }
}
