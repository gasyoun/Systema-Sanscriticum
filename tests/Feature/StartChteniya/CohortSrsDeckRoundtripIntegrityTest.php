<?php

declare(strict_types=1);

namespace Tests\Feature\StartChteniya;

use App\Models\Course;
use App\Models\Payment;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\User;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * H9300 — round-trip integrity of `srs:import-start-chteniya-cohort` (the surface of PR #5765)
 * on the 100-row synthetic feed tests/fixtures/srs-roundtrip/cohort_100.tsv (sha256 pinned below):
 * UTF-8 BOM, LF + one CRLF row, a short last row, Devanagari / Harvard-Kyoto / IAST-in-gloss,
 * canonical NFC and NFD forms, quotes, an embedded tab, repeated pairs and keys that collide
 * under a naive (glued) composite key.
 *
 * Expected values come from an independent parse of the fixture bytes with PHP's own CSV parser;
 * the re-export is a re-serialisation of what the deck holds and must equal the canonical fixture.
 *
 * Two behaviours are CHARACTERISED, not approved (see docs/SRS_ROUNDTRIP_INTEGRITY_2026-12-27.md):
 * a repeated header line and an embedded newline inside a quoted cell both turn into cards.
 */
final class CohortSrsDeckRoundtripIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = __DIR__.'/../../fixtures/srs-roundtrip/cohort_100.tsv';

    private const FIXTURE_SHA256 = '75724a5ffd9c7f32b47130c5ebe97e8468f018e940736f5f142c6179467cb9c3';

    private const HEADER = "pack\tlemma_slp1\tsurface\tgloss_ru\tgloss_en\tlocus";

    private const COLUMNS = ['pack', 'lemma_slp1', 'surface', 'gloss_ru', 'gloss_en', 'locus'];

    /** @var list<string> */
    private array $feeds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->feeds as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function test_fixture_is_the_pinned_100_row_feed_with_90_distinct_keys(): void
    {
        $rows = $this->fixtureRows();

        $this->assertCount(100, $rows);
        $this->assertCount(90, $this->expectedRows());
        $this->assertStringStartsWith("\xEF\xBB\xBF", (string) file_get_contents(self::FIXTURE), 'The feed must open with a UTF-8 BOM.');
    }

    public function test_import_writes_each_distinct_pair_once_with_byte_exact_values(): void
    {
        $this->entitle();

        $run = $this->runFeed(self::FIXTURE);

        $this->assertSame(0, $run['exit'], $run['output']);
        // Counters are per feed ROW: the 10 repeated pairs are reported as already present within the same run.
        $this->assertStringContainsString('Touched 1 deck(s), imported 90 new card(s), 10 already present.', $run['output']);
        $cards = SrsCard::query()->orderBy('id')->get();
        $this->assertCount(90, $cards);
        // First occurrence wins for the 10 repeated pairs; the short last row is padded; BOM, CRLF and NFD bytes survive.
        $this->assertSame(
            array_map(fn (array $cells): array => array_pad(array_values($cells), 8, ''), array_values($this->expectedRows())),
            $cards->map(fn (SrsCard $card): array => array_values($card->fields))->all(),
        );

        // Control: the Devanagari twins are canonically equal and byte-distinct, before and after the import.
        $nfc = $cards->firstWhere('fields.lemma_slp1', 'nfc')->fields['surface'];
        $nfd = $cards->firstWhere('fields.lemma_slp1', 'nfd')->fields['surface'];
        $this->assertNotSame($nfc, $nfd);
        $this->assertSame($nfc, \Normalizer::normalize($nfd, \Normalizer::FORM_C));
        $this->assertSame("\u{0928}\u{093C}", mb_substr($nfd, 0, 2), 'NFD twin must keep the decomposed न + ़ in the deck.');
    }

    public function test_reexport_from_the_deck_reproduces_the_canonical_fixture(): void
    {
        $this->entitle();
        $this->assertSame(0, $this->runFeed(self::FIXTURE)['exit']);

        $fromDeck = SrsCard::query()->orderBy('id')->get()
            ->map(fn (SrsCard $card): array => array_values(Arr::only($card->fields, self::COLUMNS)))->all();

        $this->assertSame($this->serializeTsv($this->expectedRows()), $this->serializeTsv($fromDeck));
    }

    public function test_rerun_adds_no_duplicates_and_rewrites_nothing(): void
    {
        $this->entitle();
        $this->assertSame(0, $this->runFeed(self::FIXTURE)['exit']);
        $cardsBefore = $this->tableSnapshot('srs_cards');
        $decksBefore = $this->tableSnapshot('srs_decks');

        $again = $this->runFeed(self::FIXTURE);

        $this->assertSame(0, $again['exit'], $again['output']);
        $this->assertStringContainsString('Touched 1 deck(s), imported 0 new card(s), 100 already present.', $again['output']);
        $this->assertSame($cardsBefore, $this->tableSnapshot('srs_cards'), 'Ids, values and timestamps of the 90 cards must be untouched.');
        $this->assertSame($decksBefore, $this->tableSnapshot('srs_decks'));
        $this->assertSame(0, DB::table('srs_review_states')->count(), 'A feed re-run must not touch review history.');
    }

    public function test_dry_run_counts_distinct_pairs_and_writes_nothing(): void
    {
        $this->entitle();

        $dry = $this->runFeed(self::FIXTURE, dryRun: true);

        $this->assertSame(0, $dry['exit'], $dry['output']);
        $this->assertStringContainsString('100 lemma row(s) in feed across 20 pack(s)', $dry['output']);
        $this->assertStringContainsString('[dry-run] 90 unique pack/lemma pair(s) in feed', $dry['output']);
        $this->assertDatabaseCount('srs_decks', 0);
        $this->assertDatabaseCount('srs_cards', 0);

        // And on a deck that already holds the feed: same count, still no write.
        $this->assertSame(0, $this->runFeed(self::FIXTURE)['exit']);
        $before = $this->tableSnapshot('srs_cards');
        $this->assertStringContainsString('[dry-run] 90 unique pack/lemma pair(s) in feed', $this->runFeed(self::FIXTURE, dryRun: true)['output']);
        $this->assertSame($before, $this->tableSnapshot('srs_cards'));
    }

    #[DataProvider('emptyKeys')]
    public function test_empty_keys_abort_the_whole_import_before_any_write(string $feed, string $error): void
    {
        $this->entitle();
        $path = $this->writeFeed($feed);

        foreach ([false, true] as $dryRun) {
            $run = $this->runFeed($path, dryRun: $dryRun);

            $this->assertSame(1, $run['exit'], ($dryRun ? 'dry-run' : 'run').': '.$run['output']);
            $this->assertStringContainsString($error, $run['output']);
        }
        $this->assertDatabaseCount('srs_decks', 0);
        $this->assertDatabaseCount('srs_cards', 0);
    }

    public static function emptyKeys(): array
    {
        return [
            'whitespace-only pack' => [self::HEADER."\n  \tx\ta\tб\tv\t1\n", 'Empty pack at line 2'],
            'empty lemma after a valid row' => [self::HEADER."\na\tx\ta\tб\tv\t1\nb\t\n", 'Empty lemma_slp1 at line 3'],
            'short row that lost its key cell' => [self::HEADER."\na\tx\ta\tб\tv\t1\nb\n", 'Empty lemma_slp1 at line 3'],
            'blank key at the end of a long feed' => [self::HEADER."\n".str_repeat("p\tl\ta\tб\tv\t1\n", 50)."p\t \t\n", 'Empty lemma_slp1 at line 52'],
        ];
    }

    #[DataProvider('headersWithoutARecord')]
    public function test_a_header_without_a_record_is_rejected_without_writes(string $feed): void
    {
        $this->entitle();
        $path = $this->writeFeed($feed);

        foreach ([false, true] as $dryRun) {
            $run = $this->runFeed($path, dryRun: $dryRun);

            $this->assertSame(1, $run['exit'], ($dryRun ? 'dry-run' : 'run').': '.$run['output']);
            $this->assertStringContainsString('Empty or malformed feed', $run['output']);
        }
        $this->assertDatabaseCount('srs_decks', 0);
        $this->assertDatabaseCount('srs_cards', 0);
    }

    public static function headersWithoutARecord(): array
    {
        return [
            'LF' => [self::HEADER."\n"],
            'CRLF' => [self::HEADER."\r\n"],
            'BOM + CRLF + blank line' => ["\xEF\xBB\xBF".self::HEADER."\r\n\r\n"],
        ];
    }

    public function test_keys_that_collide_under_a_glued_composite_key_stay_distinct_across_reruns(): void
    {
        // ("a|b","c") vs ("a","b|c") collide under pack|lemma; ("ab","c") vs ("a","bc") under pack.lemma.
        $this->assertSame('3:a|b|c', StartChteniyaSrsDeck::cardKey(['pack' => 'a|b', 'lemma_slp1' => 'c']));
        $this->assertSame('1:a|b|c', StartChteniyaSrsDeck::cardKey(['pack' => 'a', 'lemma_slp1' => 'b|c']));
        $this->assertSame('2:ab|c', StartChteniyaSrsDeck::cardKey(['pack' => 'ab', 'lemma_slp1' => 'c']));
        $this->assertSame('1:a|bc', StartChteniyaSrsDeck::cardKey(['pack' => 'a', 'lemma_slp1' => 'bc']));

        $this->entitle();
        $path = $this->writeFeed(self::HEADER."\n"
            ."a|b\tc\ta\tб\tv\t1\na\tb|c\ta\tб\tv\t2\n"
            ."x|y|z\tw\ta\tб\tv\t3\nx\ty|z|w\ta\tб\tv\t4\n"
            ."ab\tc\ta\tб\tv\t5\na\tbc\ta\tб\tv\t6\n");

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $this->assertSame(0, $this->runFeed($path)['exit']);
            $this->assertSame(6, SrsCard::query()->count(), "Six distinct pairs must stay six cards (attempt {$attempt}).");
        }

        $this->assertSame(['a|b', 'a', 'x|y|z', 'x', 'ab', 'a'],
            SrsCard::query()->orderBy('id')->get()->pluck('fields.pack')->all());
    }

    public function test_quotes_follow_csv_rules_and_a_tab_survives_inside_quotes(): void
    {
        $this->entitle();
        $path = $this->writeFeed(self::HEADER."\nq\tq1\t\"наука\"\t\"\"\"бык\"\"\"\t\"a\tb\"\t1\n");

        $this->assertSame(0, $this->runFeed($path)['exit']);

        // Bare quotes are CSV syntax (stripped); doubled quotes are data; a quoted tab is data.
        $this->assertSame(['q', 'q1', 'наука', '"бык"', "a\tb", '1'], array_values(Arr::only(SrsCard::query()->sole()->fields, self::COLUMNS)));
    }

    /**
     * OBSERVATION (H9300): the bulk import stores keys verbatim, while the tap-token writer
     * (ReadingPackController) trims lemma_slp1 — a padded feed key is a second card for the same word.
     */
    public function test_a_padded_key_is_a_distinct_key_for_the_bulk_import(): void
    {
        $this->entitle();
        $path = $this->writeFeed(self::HEADER."\np1\t l1 \ta\tб\tv\t1\np1\tl1\tb\tцарь\tking\t2\n");

        $this->assertSame(0, $this->runFeed($path)['exit']);
        $this->assertSame([' l1 ', 'l1'], SrsCard::query()->orderBy('id')->get()->pluck('fields.lemma_slp1')->all());
    }

    /**
     * CHARACTERISATION of a defect found by H9300 (D1) — not approval. The feed is split into
     * lines before any record is parsed, so a header line repeated mid-file or left at the tail
     * is not skipped: it becomes a card with pack="pack", lemma_slp1="lemma_slp1".
     * Flip these assertions when the command learns to drop repeated header lines.
     */
    public function test_characterisation_a_repeated_header_line_becomes_a_card_today(): void
    {
        $this->entitle();
        $ghost = ['pack' => 'pack', 'lemma_slp1' => 'lemma_slp1', 'surface' => 'surface', 'gloss_ru' => 'gloss_ru',
            'gloss_en' => 'gloss_en', 'locus' => 'locus', 'sentence' => '', 'target' => ''];

        $tail = $this->writeFeed(self::HEADER."\np1\tl1\ta\tкак\thow\t1\n".self::HEADER."\n");
        $run = $this->runFeed($tail);
        $this->assertSame(0, $run['exit'], 'The command reports success for a feed that contains a repeated header.');
        $this->assertSame(2, SrsCard::query()->count());
        $this->assertSame($ghost, SrsCard::query()->orderByDesc('id')->first()->fields);

        SrsCard::query()->delete();
        SrsDeck::query()->delete();
        $middle = $this->writeFeed(self::HEADER."\np1\tl1\ta\tкак\thow\t1\n".self::HEADER."\np1\tl2\tb\tцарь\tking\t2\n");
        $this->runFeed($middle);
        $this->assertSame(['l1', 'lemma_slp1', 'l2'], SrsCard::query()->orderBy('id')->get()->pluck('fields.lemma_slp1')->all(),
            'The header line lands in the deck as a card between the two real rows.');
    }

    /**
     * CHARACTERISATION of a defect found by H9300 (D2) — not approval. A quoted cell with an
     * embedded newline is cut in two by the line splitter: the first record is truncated (empty
     * glosses, padded silently) and the remainder becomes a phantom card with a garbage key.
     */
    public function test_characterisation_an_embedded_newline_truncates_a_record_and_creates_a_phantom_today(): void
    {
        $this->entitle();
        $path = $this->writeFeed("\xEF\xBB\xBF".self::HEADER."\r\np1\tl1\t\"multi\r\nline\"\tкак\thow\t1\r\np1\tl2\tx\ty\tz\t2\r\n");

        $run = $this->runFeed($path);

        $this->assertSame(0, $run['exit'], 'The command reports success for a two-record feed.');
        $cards = SrsCard::query()->orderBy('id')->get();
        $this->assertCount(3, $cards);
        $this->assertSame(['p1', 'l1', 'multi', '', '', ''], array_values(Arr::only($cards[0]->fields, self::COLUMNS)), 'The first record lost its glosses.');
        $this->assertSame(['line"', 'как', 'how', '1', '', ''], array_values(Arr::only($cards[1]->fields, self::COLUMNS)), 'The tail of the cell became a phantom card.');
        $this->assertSame(['p1', 'l2', 'x', 'y', 'z', '2'], array_values(Arr::only($cards[2]->fields, self::COLUMNS)));
    }

    private function entitle(): void
    {
        config(['features.start_chteniya_cohort' => true]);
        $course = Course::factory()->create(['slug' => 'start-chteniya']);
        config(['start_chteniya.course_slug' => $course->slug]);
        $user = User::factory()->create();
        Payment::create(['user_id' => $user->id, 'course_id' => $course->id, 'amount' => 9990, 'tariff' => 'full', 'status' => 'paid']);
    }

    private function writeFeed(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'h9300_');
        file_put_contents($path, $contents);
        $this->feeds[] = $path;

        return $path;
    }

    /** @return array{exit: int, output: string} */
    private function runFeed(string $path, bool $dryRun = false): array
    {
        $exit = Artisan::call('srs:import-start-chteniya-cohort', $dryRun ? ['--path' => $path, '--dry-run' => true] : ['--path' => $path]);

        return ['exit' => $exit, 'output' => trim(Artisan::output())];
    }

    /** @return list<list<string>> raw fixture lines as cells */
    private function fixtureRows(): array
    {
        $raw = (string) file_get_contents(self::FIXTURE);
        $this->assertSame(self::FIXTURE_SHA256, hash('sha256', $raw),
            'The feed changed. Regenerate with tests/fixtures/srs-roundtrip/generate.py and review the diff before re-pinning.');
        $this->assertStringStartsWith("\xEF\xBB\xBF", $raw);
        $lines = preg_split('/\r\n|\n|\r/', rtrim(substr($raw, 3), "\r\n"));
        $this->assertNotFalse($lines);
        $this->assertSame(explode("\t", self::HEADER), str_getcsv(array_shift($lines), "\t", '"', '\\'));

        return array_map(fn (string $line): array => array_pad(str_getcsv($line, "\t", '"', '\\'), 6, ''), $lines);
    }

    /** @return array<string, array<string, string>> distinct pack/lemma pairs in first-occurrence order */
    private function expectedRows(): array
    {
        $expected = [];
        foreach ($this->fixtureRows() as $cells) {
            $expected[$cells[0]."\0".$cells[1]] ??= array_combine(self::COLUMNS, $cells);
        }

        return $expected;
    }

    /** @param  iterable<array<string, string>|list<string>>  $rows */
    private function serializeTsv(iterable $rows): string
    {
        $cell = fn (string $value): string => preg_match('/[\t"\r\n]/', $value) ? '"'.str_replace('"', '""', $value).'"' : $value;

        return "\xEF\xBB\xBF".implode("\t", self::COLUMNS)."\n".implode("\n", array_map(
            fn (array $row): string => implode("\t", array_map($cell, array_values($row))),
            is_array($rows) ? $rows : iterator_to_array($rows),
        ))."\n";
    }

    /** @return list<array<string, mixed>> */
    private function tableSnapshot(string $table): array
    {
        return array_map(fn (object $row): array => (array) $row, DB::table($table)->orderBy('id')->get()->all());
    }
}
