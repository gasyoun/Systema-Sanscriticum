<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsReview;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SrsReviewSegmentedParentTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_segmented_parent_is_not_served_in_the_review_selector(): void
    {
        config(['srs.enabled' => true]);
        $noteType = SrsNoteType::create([
            'key' => 'segmented_parent_fixture',
            'name' => 'Fixture',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);
        $parent = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Alpha Core',
            'slug' => 'alpha-core-fixture',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        $child = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'parent_deck_id' => $parent->id,
            'name' => 'Alpha Core — top',
            'slug' => 'alpha-core-fixture-top',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(SrsReview::class)
            ->assertStatus(200)
            ->assertSet('deckId', $child->id);
        Livewire::actingAs($user)->test(SrsReview::class, ['slug' => $parent->slug])
            ->assertStatus(404);
    }
}
