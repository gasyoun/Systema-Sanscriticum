<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Livewire\SrsReview;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\SrsReviewLog;
use App\Models\SrsReviewState;
use App\Models\User;
use App\Services\Srs\Fsrs;
use App\Services\Srs\Rating;
use App\Services\Srs\ReviewService;
use App\Support\StartChteniyaSrsDeck;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * H447 — per-trainer stats dashboard over srs_review_logs: progress bar,
 * correct/incorrect ratio, error list. Same 404-when-disabled gate as the
 * review route.
 */
class SrsStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // H1145: `srs.enabled` now defaults to false (R-6). routes/web.php
        // registers `student.srs.stats` inside `if (config('srs.enabled'))`
        // at application boot — a config() override made after parent::setUp()
        // is too late for that, since the route is either registered or not
        // by the time this method's own body runs. Set the env var before
        // booting the app so the route actually gets registered.
        putenv('SRS_ENABLED=true');
        $_ENV['SRS_ENABLED'] = 'true';
        $_SERVER['SRS_ENABLED'] = 'true';

        parent::setUp();
        config(['srs.enabled' => true]);
    }

    protected function tearDown(): void
    {
        putenv('SRS_ENABLED');
        unset($_ENV['SRS_ENABLED'], $_SERVER['SRS_ENABLED']);

        parent::tearDown();
    }

    private function makeDeck(int $cardCount): SrsDeck
    {
        $noteType = SrsNoteType::create([
            'key' => 'sanskrit_basic',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['devanagari', 'translation'],
        ]);

        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => 'Test deck',
            'language' => 'sa',
            'visibility' => 'system',
        ]);

        for ($i = 0; $i < $cardCount; $i++) {
            SrsCard::create([
                'deck_id' => $deck->id,
                'direction' => 'front_back',
                'fields' => ['devanagari' => "पद{$i}", 'translation' => "meaning {$i}"],
            ]);
        }

        return $deck;
    }

    public function test_stats_page_shows_progress_and_error_list(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck(2);
        $cards = $deck->cards()->get();

        $service = new ReviewService(new Fsrs(enableFuzzing: false));
        $now = new DateTimeImmutable('2026-07-07 10:00:00');
        $service->grade($user, $cards[0], Rating::Good, null, $now);
        $service->grade($user, $cards[1], Rating::Again, null, $now);

        $response = $this->actingAs($user)->get(route('student.srs.stats'));

        $response->assertOk();
        $response->assertSee($deck->name);
        $response->assertSee('meaning 1'); // the wrong answer surfaces in the error list
    }

    public function test_error_journal_shows_the_same_faces_as_the_review_for_imported_cards(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['srs.fuzz' => false, 'srs.new_per_day' => 20, 'srs.known_words.enabled' => false]);

        $user = User::factory()->create();
        $cohortDeck = StartChteniyaSrsDeck::deckFor($user);
        $cohortCard = StartChteniyaSrsDeck::createCard($cohortDeck, [
            'pack' => 'fixture', 'lemma_slp1' => 'gam', 'surface' => 'गच्छति', 'gloss_ru' => 'идёт',
        ]);

        $deck = $this->makeDeck(0);
        $deck->update(['slug' => 'error-journal-fixture']);
        $fixtures = [
            [['iast' => 'rāma', 'translation_ru' => 'Рама'], 'rāma', 'Рама', Rating::Again],
            [['devanagari' => '', 'iast' => 'vidyā', 'translation' => 'знание'], 'vidyā', 'знание', Rating::Again],
            [['front' => 'पुस्तकम्', 'back' => 'книга'], 'पुस्तकम्', 'книга', Rating::Again],
            [['devanagari' => '0', 'translation' => 'ноль'], '0', 'ноль', Rating::Again],
            [['iast' => 'śūnya', 'translation' => '0'], 'śūnya', '0', Rating::Again],
            [['devanagari' => 'धर्म', 'translation' => 'долг'], 'धर्म', 'долг', Rating::Again],
            [['devanagari' => 'योग', 'translation' => 'йога'], 'योग', 'йога', Rating::Good],
        ];
        $cards = array_map(fn ($fixture) => [
            $deck->cards()->create(['direction' => 'front_back', 'fields' => $fixture[0]]),
            $fixture[1], $fixture[2], $fixture[3],
        ], $fixtures);

        $expected = [];
        foreach ([[$cohortDeck, [[$cohortCard, 'गच्छति', 'идёт', Rating::Again]]], [$deck, $cards]] as [$reviewDeck, $round]) {
            $slug = SrsReview::deckPathSegment($reviewDeck);
            $this->actingAs($user)->get(route('student.srs.deck', $slug))->assertOk()->assertSeeLivewire(SrsReview::class);
            $review = Livewire::actingAs($user)->test(SrsReview::class, ['slug' => $slug]);
            foreach ($round as [$card, $prompt, $answer, $rating]) {
                $review->assertViewHas('card', fn (SrsCard $visible) => $visible->id === $card->id)
                    ->assertSee($prompt)
                    ->call('reveal')
                    ->assertSee($answer)
                    ->call('grade', $rating->value, $card->id);
                $this->assertDatabaseHas('srs_review_logs', [
                    'user_id' => $user->id, 'card_id' => $card->id, 'rating' => $rating->value,
                ]);
                if ($rating === Rating::Again) {
                    $expected[] = [$prompt, $answer];
                }
            }
        }

        $response = $this->actingAs($user)->get(route('student.srs.stats'))->assertOk();
        $crawler = new Crawler($response->getContent());
        $rows = $crawler->filterXPath('//h3[normalize-space(.)="Последние ошибки"]/following-sibling::ul/li')
            ->each(fn (Crawler $row) => [$row->filter('span')->eq(0)->text(), $row->filter('span')->eq(1)->text()]);
        // Compare whole pairs without sorting the two text columns inside any pair.
        sort($expected);
        sort($rows);
        $this->assertSame($expected, $rows);
    }

    public function test_progress_does_not_show_a_full_bar_before_all_cards_are_reviewed(): void
    {
        $user = User::factory()->create();
        $deck = $this->makeDeck(200);
        $cards = $deck->cards()->orderBy('id')->get();

        $this->actingAs($user);
        $empty = $this->get(route('student.srs.stats'))->assertOk();
        $this->assertSame(0, $empty->viewData('stats')->first()['progress_pct']);

        foreach ($cards->take(199) as $card) {
            SrsReviewState::create(['user_id' => $user->id, 'card_id' => $card->id]);
        }

        foreach ([199 => 99, 200 => 100] as $reviewed => $percentage) {
            if ($reviewed === 200) {
                SrsReviewState::create(['user_id' => $user->id, 'card_id' => $cards->last()->id]);
            }
            $response = $this->get(route('student.srs.stats'))->assertOk();
            $stats = $response->viewData('stats')->first();
            $this->assertSame($reviewed, $stats['reviewed_cards']);
            $this->assertSame(200, $stats['total_cards']);
            $this->assertSame($percentage, $stats['progress_pct']);
            $crawler = new Crawler($response->getContent());
            $bar = $crawler->filter('[role="progressbar"][aria-label="Прогресс колоды Test deck"]');
            $this->assertCount(1, $bar);
            $this->assertSame((string) $reviewed, $bar->attr('aria-valuenow'));
            $this->assertSame('200', $bar->attr('aria-valuemax'));
            $this->assertSame('width: '.$percentage.'%', $bar->children('div')->attr('style'));
        }
    }

    public function test_stats_batches_thirty_decks_and_caps_errors_per_deck(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $first = $this->makeDeck(1);
        $decks = collect([$first]);
        for ($i = 1; $i <= 30; $i++) {
            $deck = SrsDeck::create([
                'note_type_id' => $first->note_type_id,
                'name' => 'Deck '.$i,
                'language' => 'sa',
                'visibility' => $i === 30 ? 'private' : 'system',
                'user_id' => $i === 30 ? $other->id : null,
            ]);
            $deck->cards()->create(['direction' => 'front_back', 'fields' => ['iast' => 'deva']]);
            $decks->push($deck);
        }

        foreach ($decks as $deck) {
            $card = $deck->cards()->firstOrFail();
            foreach (range(0, 11) as $minute) {
                SrsReviewLog::create([
                    'user_id' => $user->id,
                    'deck_id' => $deck->id,
                    'card_id' => $card->id,
                    'rating' => Rating::Again->value,
                    'state' => 1,
                    'scheduled_days' => 0,
                    'reviewed_at' => sprintf('2026-07-07 10:%02d:00', $minute),
                ]);
            }
        }

        DB::enableQueryLog();
        try {
            $response = $this->actingAs($user)->get(route('student.srs.stats'));
            $queries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'srs_'));
        } finally {
            DB::disableQueryLog();
        }

        $response->assertOk();
        $stats = $response->viewData('stats');
        $this->assertCount(30, $stats);
        $this->assertCount(5, $queries);
        foreach ($stats as $item) {
            $this->assertSame(12, $item['total_reviews']);
            $this->assertSame(0, $item['correct']);
            $this->assertCount(10, $item['errors']);
            $this->assertSame('10:11', $item['errors']->first()->reviewed_at->format('H:i'));
            $this->assertSame('10:02', $item['errors']->last()->reviewed_at->format('H:i'));
        }
    }

    public function test_stats_route_aborts_when_flag_disabled(): void
    {
        config(['srs.enabled' => false]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/dvaram/koloda/stats');

        $response->assertNotFound();
    }
}
