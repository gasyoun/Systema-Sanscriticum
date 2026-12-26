<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Models\ActivityEvent;
use App\Models\SrsDeck;
use App\Models\User;
use App\Services\StartChteniyaProgress;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CohortDeckCountersTest extends TestCase
{
    use RefreshDatabase;

    public function test_added_and_unique_counts_include_legacy_duplicate_cohort_decks(): void
    {
        $user = User::factory()->create();
        $first = StartChteniyaSrsDeck::deckFor($user);
        $second = SrsDeck::create([
            'user_id' => $user->id,
            'note_type_id' => $first->note_type_id,
            'name' => 'Legacy duplicate cohort deck',
            'slug' => 'legacy-cohort-'.$user->id,
            'language' => 'sa',
            'visibility' => 'private',
        ]);
        StartChteniyaSrsDeck::createCard($second, ['pack' => 'fixture', 'lemma_slp1' => 'rAma']);
        DB::table('activity_events')->insert([
            'user_id' => $user->id,
            'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
            'event_data' => json_encode(['pack' => 'fixture', 'lemma_slp1' => 'rAma'], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame(1, StartChteniyaProgress::uniqueLemmaCountFor($user));
        $row = StartChteniyaProgress::topStalledLemmas(10)->first();
        $this->assertSame(1, $row['added']);
    }
}
