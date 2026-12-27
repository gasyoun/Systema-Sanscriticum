<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Models\ActivityEvent;
use App\Models\User;
use App\Services\StartChteniyaProgress;
use App\Support\ClubFreeTierSrsDeck;
use App\Support\GrammarLabSrsDeck;
use App\Support\HindiMySrsDeck;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GeneratedDeckIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_generated_private_decks_keep_identity_after_slug_rename(): void
    {
        $user = User::factory()->create();
        foreach ([
            [StartChteniyaSrsDeck::class, 'renamed-cohort'],
            [GrammarLabSrsDeck::class, 'renamed-grammar'],
            [HindiMySrsDeck::class, 'renamed-hindi'],
            [ClubFreeTierSrsDeck::class, 'renamed-club'],
        ] as [$class, $slug]) {
            $original = $class::deckFor($user);
            $original->update(['slug' => $slug]);

            $this->assertSame($original->id, $class::deckFor($user)->id, $class);
        }
    }

    public function test_progress_still_counts_a_card_in_a_renamed_cohort_deck(): void
    {
        $student = User::factory()->create();
        DB::table('activity_events')->insert([
            'user_id' => $student->id,
            'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
            'event_data' => json_encode(['pack' => 'fixture', 'lemma_slp1' => 'rAma'], JSON_THROW_ON_ERROR),
        ]);
        $deck = StartChteniyaSrsDeck::deckFor($student);
        StartChteniyaSrsDeck::createCard($deck, ['pack' => 'fixture', 'lemma_slp1' => 'rAma']);
        $deck->update(['slug' => 'renamed-cohort']);

        $this->assertSame($deck->id, StartChteniyaSrsDeck::deckFor($student)->id);
        $this->assertSame(1, StartChteniyaProgress::topStalledLemmas(10)->first()['added']);
    }
}
