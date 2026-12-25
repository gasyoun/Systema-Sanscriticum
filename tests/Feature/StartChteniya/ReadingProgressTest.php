<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Filament\Pages\StartChteniyaStalledLemmas;
use App\Models\ActivityEvent;
use App\Models\Course;
use App\Models\Payment;
use App\Models\SrsCard;
use App\Models\User;
use App\Services\StartChteniyaProgress;
use App\Support\Roles;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H2107 — student progress (token-lookup % + unique-lemma count) and the data
 * feeding the teacher stalled-lemma view. Asserted against the REAL pinned
 * freeze, same discipline as CabinetReadingPackSrsTest.
 */
class ReadingProgressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    private function cohortCourse(): Course
    {
        $course = Course::factory()->create(['slug' => 'start-chteniya']);
        config(['start_chteniya.course_slug' => $course->slug]);

        return $course;
    }

    private function entitledUser(?Course $course = null): User
    {
        $course ??= $this->cohortCourse();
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

    private function enableBothGates(): void
    {
        config([
            'features.kosha_reader' => true,
            'features.start_chteniya_cohort' => true,
        ]);
    }

    #[Test]
    public function opening_a_word_logs_a_lookup_event_once_per_position(): void
    {
        $this->enableBothGates();
        $user = $this->entitledUser();

        $this->actingAs($user)
            ->post('/dvaram/reading/hitopadesa-0/lookup', ['sentence' => 0, 'token' => 0])
            ->assertNoContent();
        $this->actingAs($user)
            ->post('/dvaram/reading/hitopadesa-0/lookup', ['sentence' => 0, 'token' => 0])
            ->assertNoContent();

        $this->assertSame(2, ActivityEvent::query()
            ->where('user_id', $user->id)
            ->where('event_type', ActivityEvent::TYPE_READING_TOKEN_LOOKUP)
            ->count());
    }

    #[Test]
    public function lookup_requires_entitlement_and_positions(): void
    {
        $this->enableBothGates();
        $course = $this->cohortCourse();

        $this->actingAs(User::factory()->create())
            ->post('/dvaram/reading/hitopadesa-0/lookup', ['sentence' => 0, 'token' => 0])
            ->assertNotFound();

        $this->actingAs($this->entitledUser($course))
            ->post('/dvaram/reading/hitopadesa-0/lookup', [])
            ->assertSessionHasErrors(['sentence', 'token']);
    }

    #[Test]
    public function lookup_percent_reflects_distinct_lemmas_looked_up(): void
    {
        $this->enableBothGates();
        $user = $this->entitledUser();

        $pack = json_decode(
            (string) file_get_contents(resource_path('data/cohort_start_chteniya/hitopadesa-0.json')),
            true,
        );
        $total = StartChteniyaProgress::lemmaBearingTokenCount($pack);
        $this->assertGreaterThan(0, $total);

        $this->assertSame(0, StartChteniyaProgress::lookupPercentFor($user, $pack));

        $this->actingAs($user)->post('/dvaram/reading/hitopadesa-0/lookup', ['sentence' => 0, 'token' => 0]);

        $expected = (int) round(1 / $total * 100);
        $this->assertSame($expected, StartChteniyaProgress::lookupPercentFor($user->fresh(), $pack));
    }

    public function test_lookup_percent_counts_all_token_occurrences_of_viewed_slp1(): void
    {
        $this->enableBothGates();
        $user = $this->entitledUser();

        $pack = json_decode(
            (string) file_get_contents(resource_path('data/cohort_start_chteniya/hitopadesa-0.json')),
            true,
        );
        $total = StartChteniyaProgress::lemmaBearingTokenCount($pack);

        $target = null;
        $occurrences = 0;
        foreach ($pack['sentences'] as $sentenceIndex => $sentence) {
            foreach ($sentence['tokens'] as $tokenIndex => $token) {
                if (empty($token['lemma'])) {
                    continue;
                }

                $lemma = trim((string) $token['lemma']);
                $slp1 = trim((string) ($token['slp1'] ?? ''));
                if (($slp1 !== '' ? $slp1 : $lemma) !== 'SAstra') {
                    continue;
                }

                $occurrences++;
                $target ??= [$sentenceIndex, $tokenIndex];
            }
        }
        $this->assertNotNull($target);
        $this->assertGreaterThan(1, $occurrences);

        $this->actingAs($user)->post('/dvaram/reading/hitopadesa-0/lookup', [
            'sentence' => $target[0],
            'token' => $target[1],
        ])->assertNoContent();

        $event = ActivityEvent::query()
            ->where('user_id', $user->id)
            ->where('event_type', ActivityEvent::TYPE_READING_TOKEN_LOOKUP)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('SAstra', $event->event_data['lemma_slp1']);

        $expected = (int) round($occurrences / $total * 100);
        $this->assertSame($expected, StartChteniyaProgress::lookupPercentFor($user->fresh(), $pack));
    }

    public function test_lookup_percent_uses_the_written_key_transformation_and_ignores_foreign_keys(): void
    {
        $user = User::factory()->create();
        $pack = [
            'slug' => 'synthetic-pack',
            'sentences' => [[
                'tokens' => [
                    ['lemma' => 'rāma', 'slp1' => ' rAma '],
                    ['lemma' => 'rāma', 'slp1' => ' rAma '],
                    ['lemma' => 'rāma', 'slp1' => ' rAma '],
                    ['lemma' => 'vana'],
                    ['lemma' => 'deva', 'slp1' => 'deva'],
                    ['lemma' => '', 'slp1' => 'no-lemma'],
                ],
            ]],
        ];

        foreach (['rAma', 'vana', 'not-in-pack'] as $lemmaSlp1) {
            ActivityEvent::create([
                'user_id' => $user->id,
                'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
                'event_data' => [
                    'pack' => 'synthetic-pack',
                    'lemma_slp1' => $lemmaSlp1,
                    'surface' => '',
                ],
                'created_at' => now(),
            ]);
        }

        $this->assertSame(5, StartChteniyaProgress::lemmaBearingTokenCount($pack));
        $this->assertSame(80, StartChteniyaProgress::lookupPercentFor($user, $pack));

        ActivityEvent::create([
            'user_id' => $user->id,
            'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
            'event_data' => ['pack' => 'synthetic-pack', 'lemma_slp1' => 'deva'],
            'created_at' => now(),
        ]);
        $this->assertSame(100, StartChteniyaProgress::lookupPercentFor($user, $pack));
    }

    #[Test]
    public function unique_lemma_count_reflects_the_cohort_srs_deck(): void
    {
        $this->enableBothGates();
        $user = $this->entitledUser();

        $this->assertSame(0, StartChteniyaProgress::uniqueLemmaCountFor($user));
        $this->actingAs($user)->get('/dvaram/reading')
            ->assertOk()
            ->assertSeeText('0 лемм.');

        $this->actingAs($user)->post('/dvaram/reading/hitopadesa-0/srs', ['sentence' => 0, 'token' => 0]);

        $this->assertSame(1, StartChteniyaProgress::uniqueLemmaCountFor($user->fresh()));
        $this->get('/dvaram/reading/hitopadesa-0')
            ->assertOk()
            ->assertSeeText('1 лемма');
    }

    public function test_cohort_progress_counts_distinct_case_sensitive_lemmas_across_packs(): void
    {
        $this->enableBothGates();
        $user = $this->entitledUser();
        $deck = StartChteniyaSrsDeck::deckFor($user);

        foreach ([['first', 'bala'], ['second', 'bala'], ['second', 'bAla'], ['second', '']] as [$pack, $lemma]) {
            StartChteniyaSrsDeck::createCard($deck, ['pack' => $pack, 'lemma_slp1' => $lemma]);
        }

        // Legacy/manual cards may have JSON null or no lemma key at all. The
        // MySQL JSON selector otherwise turns JSON null into the text "null".
        foreach ([['lemma_slp1' => null], ['pack' => 'first']] as $fields) {
            SrsCard::create(['deck_id' => $deck->id, 'direction' => 'front_back', 'fields' => $fields]);
        }
        StartChteniyaSrsDeck::createCard($deck, ['pack' => 'third', 'lemma_slp1' => '0']);

        $otherDeck = StartChteniyaSrsDeck::deckFor(User::factory()->create());
        StartChteniyaSrsDeck::createCard($otherDeck, ['pack' => 'first', 'lemma_slp1' => 'vana']);

        $this->actingAs($user)->get('/dvaram/reading')->assertOk()
            ->assertViewHas('uniqueLemmas', 3)
            ->assertSeeText('3 леммы.');
        $this->get('/dvaram/reading/hitopadesa-0')->assertOk()
            ->assertViewHas('unique_lemmas', 3);
    }

    #[Test]
    public function top_stalled_lemmas_ranks_lookups_that_never_converted(): void
    {
        $this->enableBothGates();
        $course = $this->cohortCourse();
        $stuck = $this->entitledUser($course);
        $converted = $this->entitledUser($course);

        // Both students look up the same first token repeatedly.
        foreach ([$stuck, $converted] as $student) {
            $this->actingAs($student)->post('/dvaram/reading/hitopadesa-0/lookup', ['sentence' => 0, 'token' => 0]);
            $this->actingAs($student)->post('/dvaram/reading/hitopadesa-0/lookup', ['sentence' => 0, 'token' => 0]);
        }
        // Only $converted actually collects it.
        $this->actingAs($converted)->post('/dvaram/reading/hitopadesa-0/srs', ['sentence' => 0, 'token' => 0]);

        $rows = StartChteniyaProgress::topStalledLemmas(10);
        $this->assertNotEmpty($rows);

        $top = $rows->first();
        $this->assertSame('hitopadesa-0', $top['pack']);
        $this->assertSame(4, $top['lookups']); // 2 students × 2 opens each
        $this->assertSame(2, $top['students']);
        $this->assertSame(1, $top['added']); // only $converted collected it
        $this->assertSame(3, $top['stalled_score']); // 4 lookups - 1 converted student
    }

    public function test_stalled_lemma_report_reads_only_required_fields_across_chunks(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $events = [];
        foreach (range(1, 1001) as $i) {
            $events[] = [
                'user_id' => $i % 2 === 0 ? $first->id : $second->id,
                'event_type' => ActivityEvent::TYPE_READING_TOKEN_LOOKUP,
                'event_data' => json_encode(['pack' => 'synthetic-pack', 'lemma_slp1' => $i <= 600 ? 'rAma' : 'deva']),
                'created_at' => now(),
            ];
        }
        foreach (array_chunk($events, 100) as $chunk) {
            DB::table('activity_events')->insert($chunk);
        }
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(StartChteniyaStalledLemmas::getUrl(panel: 'admin'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $reads = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'activity_events')
            && in_array(ActivityEvent::TYPE_READING_TOKEN_LOOKUP, $query['bindings'], true));
        $this->assertCount(2, $reads);
        foreach ($reads as $query) {
            $sql = strtolower(str_replace(['"', chr(96)], '', $query['query']));
            $this->assertStringStartsWith('select id, user_id, event_data from activity_events', $sql);
        }

        $crawler = new Crawler($response->getContent());
        $rows = $crawler->filter('table tbody tr')->each(fn ($row): array => $row->filter('td')->each(fn ($cell): string => $cell->text()));
        $this->assertSame([
            ['rAma', 'synthetic-pack', '600', '2', '0'],
            ['deva', 'synthetic-pack', '401', '2', '0'],
        ], $rows);
    }

    #[Test]
    public function the_srs_deck_slug_matches_what_stalled_lemmas_queries(): void
    {
        // Guards the raw srs_decks subquery in StartChteniyaProgress::topStalledLemmas
        // against a table/column rename that the Eloquent-based paths would not catch.
        $this->assertTrue(Schema::hasTable('srs_decks'));
        $this->assertTrue(Schema::hasColumns('srs_decks', ['slug', 'user_id']));
        $this->assertSame('start-chteniya-cohort', StartChteniyaSrsDeck::DECK_SLUG);
    }
}
