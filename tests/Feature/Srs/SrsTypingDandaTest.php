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
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class SrsTypingDandaTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['रामः', 'रामः।', Rating::Good])]
    #[TestWith(['रामः॥', 'रामः', Rating::Good])]
    #[TestWith(['rāmaḥ', "ra\u{0304}maḥ\u{00A0}।", Rating::Good])]
    #[TestWith(['रामः', 'रामः.', Rating::Good])]
    #[TestWith(['रामः', 'राम', Rating::Hard])]
    #[TestWith(['रामः वनम्', 'रामः।वनम्', Rating::Hard])]
    #[TestWith(['।', '।', Rating::Good])]
    #[TestWith(['रामः', '।', Rating::Again])]
    public function test_typing_review_grades_a_terminal_sentence_mark_without_ignoring_significant_characters(
        string $expected,
        string $typed,
        Rating $rating,
    ): void {
        config(['srs.enabled' => true]);
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $noteType = SrsNoteType::create([
            'key' => 'fixture-danda',
            'name' => 'Тест пунктуации',
            'language' => 'sa',
            'fields' => ['front', 'back'],
        ]);
        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Учебная колода',
            'slug' => 'fixture-danda',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        $card = SrsCard::create([
            'deck_id' => $deck->id,
            'direction' => 'front_back',
            'fields' => ['front' => 'Введите ответ', 'back' => $expected],
        ]);

        Livewire::actingAs($user)
            ->withQueryParams(['mode' => 'typing'])
            ->test(SrsReview::class, ['slug' => $deck->slug])
            ->assertSet('mode', 'typing')
            ->set('typedAnswer', $typed)
            ->call('submitTyping', $card->id);

        $this->assertDatabaseHas('srs_review_logs', [
            'user_id' => $user->id,
            'card_id' => $card->id,
            'rating' => $rating->value,
        ]);
        $this->assertDatabaseCount('srs_review_logs', 1);
    }
}
