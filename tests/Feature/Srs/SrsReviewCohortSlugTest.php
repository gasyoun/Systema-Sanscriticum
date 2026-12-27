<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsReview;
use App\Models\User;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsReviewCohortSlugTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_students_with_their_own_cohort_decks_can_open_the_shared_slug(): void
    {
        config(['srs.enabled' => true]);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $firstDeck = StartChteniyaSrsDeck::deckFor($first);
        $secondDeck = StartChteniyaSrsDeck::deckFor($second);

        $this->assertSame($firstDeck->slug, $secondDeck->slug);

        Livewire::actingAs($first)->test(SrsReview::class, ['slug' => StartChteniyaSrsDeck::DECK_SLUG])
            ->assertStatus(200)
            ->assertSet('deckId', $firstDeck->id);
        Livewire::actingAs($second)->test(SrsReview::class, ['slug' => StartChteniyaSrsDeck::DECK_SLUG])
            ->assertStatus(200)
            ->assertSet('deckId', $secondDeck->id);
    }
}
