<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Filament\Pages\StartChteniyaStalledLemmas;
use App\Models\ActivityEvent;
use App\Models\User;
use App\Services\StartChteniyaProgress;
use App\Support\Roles;
use App\Support\StartChteniyaSrsDeck;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StalledLemmasReadQueriesTest extends TestCase
{
    use RefreshDatabase;

    private function lookup(User $student, string $pack, string $lemma): void
    {
        DB::table('activity_events')->insert([
            'user_id' => $student->id,
            'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
            'event_data' => json_encode(['pack' => $pack, 'lemma_slp1' => $lemma], JSON_THROW_ON_ERROR),
        ]);
    }

    private function deck(User $student, int $noteType, string $slug): int
    {
        return DB::table('srs_decks')->insertGetId([
            'user_id' => $student->id,
            'note_type_id' => $noteType,
            'slug' => $slug,
            'name' => 'Учебная фикстура',
        ]);
    }

    private function card(int $deck, string $pack, string $lemma): void
    {
        DB::table('srs_cards')->insert([
            'deck_id' => $deck,
            'fields' => json_encode(['pack' => $pack, 'lemma_slp1' => $lemma], JSON_THROW_ON_ERROR),
        ]);
    }

    public function test_separator_in_pack_does_not_merge_lookup_counts(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $student = User::factory()->create();
        $this->lookup($student, 'a|b', 'c');
        $this->lookup($student, 'a', 'b|c');
        $deck = StartChteniyaSrsDeck::deckFor($student);
        $this->card($deck->id, 'a', 'b|c');
        $rows = StartChteniyaProgress::topStalledLemmas(30)->keyBy('pack');
        $this->assertCount(2, $rows);
        $this->assertSame(0, $rows['a|b']['added']);
        $this->assertSame(1, $rows['a']['added']);
    }

    public function test_admin_read_batches_cards_without_merging_packs_or_lookers(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['is_admin' => true, 'role' => Roles::ADMIN]));
        [$first, $second, $noLookup] = User::factory()->count(3)->create()->all();
        $note = DB::table('srs_note_types')->insertGetId([
            'key' => 'fixture-stalled-lemmas',
            'name' => 'Учебная фикстура',
            'language' => 'sa',
            'fields' => '["pack","lemma_slp1"]',
        ]);
        $firstDeck = $this->deck($first, $note, StartChteniyaSrsDeck::DECK_SLUG);
        $secondDeck = $this->deck($second, $note, StartChteniyaSrsDeck::DECK_SLUG);
        $outsiderDeck = $this->deck($noLookup, $note, StartChteniyaSrsDeck::DECK_SLUG);
        $otherDeck = $this->deck($first, $note, 'fixture-other-deck');

        $this->lookup($first, 'fixture-a', 'rAma');
        $this->lookup($first, 'fixture-a', 'rAma');
        $this->lookup($second, 'fixture-a', 'rAma');
        $this->lookup($second, 'fixture-b', 'rAma');
        $this->lookup($first, 'fixture-a', 'rama');
        for ($i = 1; $i <= 24; $i++) {
            $this->lookup($first, 'fixture-a', 'synthetic-'.$i);
        }

        $this->card($firstDeck, 'fixture-a', 'rAma');
        $this->card($firstDeck, 'fixture-a', 'rAma'); // existing duplicate cards still count as two
        $this->card($secondDeck, 'fixture-b', 'rAma');
        $this->card($outsiderDeck, 'fixture-a', 'rAma'); // student never looked it up
        $this->card($firstDeck, 'fixture-b', 'rAma'); // this student only looked it up in pack A
        $this->card($otherDeck, 'fixture-a', 'rAma');

        $rows = StartChteniyaProgress::topStalledLemmas(30)
            ->keyBy(fn (array $row): string => $row['pack'].'|'.$row['lemma_slp1']);
        $this->assertSame(27, $rows->count());
        $this->assertSame(3, $rows['fixture-a|rAma']['lookups']);
        $this->assertSame(2, $rows['fixture-a|rAma']['students']);
        $this->assertSame(2, $rows['fixture-a|rAma']['added']);
        $this->assertSame(1, $rows['fixture-a|rAma']['stalled_score']);
        $this->assertSame(1, $rows['fixture-b|rAma']['added']);
        $this->assertSame(0, $rows['fixture-a|rama']['added']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->get(StartChteniyaStalledLemmas::getUrl())
                ->assertOk()
                ->assertSee('Топ застрявших лемм')
                ->assertSee('rAma');

            $cardQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match(
                '/\bfrom\s+["\x60]?srs_cards\b/i',
                $query['query'],
            ) === 1 && in_array(StartChteniyaSrsDeck::DECK_SLUG, $query['bindings'], true));
            $this->assertCount(1, $cardQueries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        Queue::assertNothingPushed();
    }
}
