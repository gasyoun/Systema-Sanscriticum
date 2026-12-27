<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Exports\SrsCardExporter;
use App\Filament\Imports\SrsCardImporter;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\SrsReviewLog;
use App\Models\SrsReviewState;
use App\Models\User;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Csv\Bom;
use League\Csv\Reader;
use League\Csv\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * H9300 — round-trip integrity of the Filament CSV export → import → re-export for SrsCard
 * (the surface of PR #5768), on 100 synthetic records from
 * tests/fixtures/srs-roundtrip/srs_cards_100.json (sha256 pinned below).
 *
 * The test drives the SAME code the cabinet does: SrsCardExporter + League CSV writer with a
 * UTF-8 BOM (PrepareCsvExport / ExportCsv), the header auto-mapping of ImportAction
 * (CanImportRecords → ImportColumn::getGuesses) and the per-row try/catch of ImportCsv.
 *
 * Two round-trip asymmetries are CHARACTERISED here, not approved — see
 * docs/SRS_ROUNDTRIP_INTEGRITY_2026-12-27.md: records with `expect` in the fixture are the
 * ones known not to come back byte-identical (5 trimmed at import, 5 formula-guarded at
 * export). Every other record must survive byte-exact.
 */
final class SrsCardCsvRoundtripIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = __DIR__.'/../../fixtures/srs-roundtrip/srs_cards_100.json';

    private const FIXTURE_SHA256 = 'b8e46518e5577d1844032c2ae4bee04874c248a36b24741bacc20e218b7e39aa';

    public function test_fixture_is_the_pinned_synthetic_corpus(): void
    {
        $records = $this->corpus();
        $asymmetric = array_values(array_filter($records, fn (array $record): bool => isset($record['expect'])));

        $this->assertCount(100, $records);
        $this->assertSame(['trim', 'trim', 'trim', 'trim', 'trim', 'guard', 'guard', 'guard', 'guard', 'guard'],
            array_map(fn (array $record): string => $record['group'], $asymmetric),
            'Exactly 5 trim + 5 guard records carry an authored `expect`; a new asymmetry must be ruled on, not absorbed.');
        $this->assertSame(50, count(array_filter($records, fn (array $record): bool => $record['direction'] === 'back_front')));
    }

    public function test_the_corpus_really_contains_byte_distinct_nfc_and_nfd_forms(): void
    {
        // Control for the round-trip test: otherwise "NFD preserved" could pass on data that never differed from NFC.
        $byGroup = [];
        foreach ($this->corpus() as $record) {
            $byGroup[$record['group']][] = $record;
        }
        $this->assertCount(10, $byGroup['nfd']);

        $decomposable = 0;
        foreach ($byGroup['nfd'] as $record) {
            foreach (['devanagari', 'iast', 'cyrillic'] as $field) {
                $value = $record['fields'][$field] ?? '';
                if (\Normalizer::normalize($value, \Normalizer::FORM_D) === \Normalizer::normalize($value, \Normalizer::FORM_C)) {
                    continue;
                }
                $decomposable++;
                $this->assertSame($value, \Normalizer::normalize($value, \Normalizer::FORM_D), "{$field} must be in NFD");
                $this->assertNotSame($value, \Normalizer::normalize($value, \Normalizer::FORM_C), "{$field} must differ from NFC byte-wise");
            }
        }
        $this->assertGreaterThanOrEqual(10, $decomposable);

        $devanagariNfd = $byGroup['nfd'][9]['fields']['devanagari'];
        $devanagariNfc = $byGroup['special'][1]['fields']['devanagari'];
        $this->assertNotSame($devanagariNfc, $devanagariNfd);
        $this->assertSame($devanagariNfc, \Normalizer::normalize($devanagariNfd, \Normalizer::FORM_C),
            'Devanagari ऩ (U+0929) ↔ ऩ (U+0928 U+093C) must be a canonical pair');
    }

    public function test_export_import_reexport_preserves_values_and_direction_of_100_records(): void
    {
        $records = $this->corpus();
        $count = count($records);
        $deck = $this->seedSourceCards($records);
        $labels = $this->exportLabels();

        $export1 = $this->exportCsv($deck);
        $this->assertStringStartsWith(Bom::Utf8->value, $export1, 'Export must carry the UTF-8 BOM an Excel round-trip relies on.');

        $import = $this->importCsv($export1);
        $this->assertSame(0, $import['failed'], 'Every exported row must import. Failures: '.implode(' | ', $import['errors']));
        $this->assertSame($count, $import['successful']);
        $this->assertDatabaseCount('srs_cards', $count * 2);

        $export2 = $this->exportCsv($deck);
        $rows1 = $this->dataRows($export1);
        $rows2 = $this->dataRows($export2);
        $this->assertCount($count, $rows1);
        $this->assertCount($count * 2, $rows2);
        $imported = SrsCard::query()->where('id', '>', $count)->orderBy('id')->get()->values();

        foreach ($records as $index => $record) {
            $message = fn (string $what): string => "record {$record['n']} [{$record['group']}]: {$what} did not survive export → import → re-export";

            // Re-export of the imported card against the first export of the source card — every column but the row id.
            $expectedRow = $rows1[$index];
            foreach ($record['expect'] ?? [] as $field => $value) {
                $expectedRow[$labels[$field]] = $value;
            }
            $this->assertSame(Arr::except($expectedRow, $labels['id']), Arr::except($rows2[$count + $index], $labels['id']), $message('the row'));

            $this->assertSame($record['direction'], $rows2[$count + $index][$labels['direction']], $message('direction (re-exported)'));
            $this->assertSame($record['direction'], $imported[$index]->direction, $message('direction (stored)'));

            $expectedFields = array_merge($record['fields'], $record['expect'] ?? []);
            $this->assertSame($expectedFields, array_intersect_key($imported[$index]->fields, $expectedFields), $message('stored fields'));
            $this->assertSame([], array_diff(array_keys($imported[$index]->fields), ['devanagari', 'iast', 'cyrillic', 'translation', 'alt_answers']),
                $message('field set — the importer invented a field'));
        }

        $this->assertSame(50, count(array_filter(array_slice($rows2, $count), fn (array $row): bool => $row[$labels['direction']] === 'back_front')),
            'All 50 reverse cards must still be reverse after the round trip.');
    }

    /**
     * CHARACTERISATION (H9300): SrsCardImporter::resolveRecord() always returns a new card, so the
     * importer is bulk-ADD by design (H1487) — importing the same export twice doubles the deck.
     * The handoff's «повтор не добавляет дублей» therefore does NOT hold on this surface; what
     * does hold is the PR #5768 invariant: existing cards and their review history are never rewritten.
     */
    public function test_reimport_adds_a_copy_and_leaves_original_cards_and_their_history_untouched(): void
    {
        $records = $this->corpus();
        $count = count($records);
        $deck = $this->seedSourceCards($records);

        $export = $this->exportCsv($deck);
        $this->assertSame(0, $this->importCsv($export)['failed']);

        $cardsBefore = $this->tableSnapshot('srs_cards');
        $statesBefore = $this->tableSnapshot('srs_review_states');
        $logsBefore = $this->tableSnapshot('srs_review_logs');
        $this->assertCount($count * 2, $cardsBefore);
        $this->assertCount($count, $statesBefore);
        $this->assertCount($count * 2, $logsBefore);

        $this->assertSame(0, $this->importCsv($export)['failed']);
        $this->assertSame(0, $this->importCsv($export)['failed']);
        $cardsAfter = $this->tableSnapshot('srs_cards');
        $this->assertCount($count * 4, $cardsAfter, 'Each re-import adds a full copy: 100 → 200 → 300 → 400.');

        // History is bound to the original cards: identical rows, and the copies carry none.
        $this->assertSame($statesBefore, $this->tableSnapshot('srs_review_states'));
        $this->assertSame($logsBefore, $this->tableSnapshot('srs_review_logs'));
        $this->assertSame(array_slice($cardsBefore, 0, $count * 2), array_slice($cardsAfter, 0, $count * 2),
            'Cards that existed before the re-imports (fields, direction, timestamps) must be byte-identical afterwards.');
        $copies = array_column(array_slice($cardsAfter, $count * 2), 'id');
        $this->assertSame(0, DB::table('srs_review_states')->whereIn('card_id', $copies)->count());
        $this->assertSame(0, DB::table('srs_review_logs')->whereIn('card_id', $copies)->count());
    }

    public function test_a_repeated_header_row_is_rejected_and_never_becomes_a_card(): void
    {
        $deck = $this->seedSourceCards(array_slice($this->corpus(), 0, 3));
        $lines = explode("\n", $this->exportCsv($deck));
        $header = substr($lines[0], strlen(Bom::Utf8->value));
        $labels = $this->exportLabels();

        // Header repeated mid-file and once more at the tail with no record after it.
        $withRepeatedHeader = implode("\n", [$lines[0], $lines[1], $header, $lines[2], $lines[3], $header])."\n";
        $result = $this->importCsv($withRepeatedHeader);

        // Same shape as ImportCsv::handle(): bad rows are logged, the rest of the file still imports.
        $this->assertSame(3, $result['successful']);
        $this->assertSame(2, $result['failed']);
        $this->assertDatabaseCount('srs_cards', 6);
        $this->assertSame(0, SrsCard::query()->where('fields->translation', $labels['translation'])->count());
        $this->assertSame(0, SrsCard::query()->where('fields->iast', $labels['iast'])->count());
    }

    #[DataProvider('rowsWithoutAUsableKey')]
    public function test_rows_without_a_usable_key_never_become_a_card(array $row, string $expectedException): void
    {
        $this->seedSourceCards(array_slice($this->corpus(), 0, 1));

        try {
            (new SrsCardImporter(new Import, self::columnMap(), []))($row);
            $this->fail('A row without a usable key must not be imported.');
        } catch (RowImportFailedException|ValidationException $exception) {
            $this->assertInstanceOf($expectedException, $exception);
            $this->assertDatabaseCount('srs_cards', 1);
        }
    }

    public static function rowsWithoutAUsableKey(): array
    {
        return [
            'blank deck' => [['deck_id' => '', 'translation' => 'учение'], RowImportFailedException::class],
            'non-numeric deck' => [['deck_id' => 'ID колоды', 'translation' => 'учение'], RowImportFailedException::class],
            'unknown deck' => [['deck_id' => '987654', 'translation' => 'учение'], ValidationException::class],
            'blank translation' => [['deck_id' => '1', 'translation' => '   '], ValidationException::class],
        ];
    }

    public function test_a_blank_direction_cell_is_not_a_key_and_defaults_to_face_to_back(): void
    {
        $this->seedSourceCards(array_slice($this->corpus(), 0, 1));

        (new SrsCardImporter(new Import, self::columnMap(), []))(['deck_id' => '1', 'translation' => 'учение', 'direction' => '']);

        $this->assertSame('front_back', SrsCard::query()->orderByDesc('id')->first()->direction);
    }

    private function corpus(): array
    {
        $bytes = file_get_contents(self::FIXTURE);

        $this->assertSame(self::FIXTURE_SHA256, hash('sha256', (string) $bytes),
            'The corpus changed. Regenerate with tests/fixtures/srs-roundtrip/generate.py and review the diff before re-pinning.');

        return json_decode((string) $bytes, true, 512, JSON_THROW_ON_ERROR)['records'];
    }

    /** Creates the deck, the source cards and a review history for each of them. */
    private function seedSourceCards(array $records): SrsDeck
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['srs.enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $type = SrsNoteType::create(['key' => 'h9300_roundtrip', 'name' => 'H9300 round-trip', 'language' => 'sa',
            'fields' => ['devanagari', 'iast', 'cyrillic', 'translation']]);
        $deck = SrsDeck::create(['note_type_id' => $type->id, 'name' => 'H9300 synthetic', 'slug' => 'h9300-synthetic-roundtrip',
            'language' => 'sa', 'visibility' => 'system']);
        $student = User::factory()->create();

        foreach ($records as $index => $record) {
            $card = SrsCard::create(['deck_id' => $deck->id, 'direction' => $record['direction'], 'fields' => $record['fields']]);
            SrsReviewState::create(['user_id' => $student->id, 'card_id' => $card->id, 'stability' => 1.5 + $index, 'difficulty' => 7.25,
                'due' => '2026-12-30 10:00:00', 'reps' => 3, 'lapses' => 1, 'state' => 2, 'step' => null, 'last_review' => '2026-12-20 10:00:00']);
            foreach ([3, 4] as $rating) {
                SrsReviewLog::create(['user_id' => $student->id, 'card_id' => $card->id, 'deck_id' => $deck->id, 'rating' => $rating, 'state' => 2,
                    'elapsed_ms' => 1200 + $index, 'scheduled_days' => $rating, 'stability_after' => 1.5 + $index, 'difficulty_after' => 7.25,
                    'reviewed_at' => '2026-12-20 10:00:00']);
            }
        }

        return $deck;
    }

    /** @return array<string, string> exporter column name → CSV header label */
    private function exportLabels(): array
    {
        $labels = [];
        foreach (SrsCardExporter::getColumns() as $column) {
            $labels[$column->getName()] = $column->getLabel();
        }

        return $labels;
    }

    /** Same writer path as PrepareCsvExport (BOM + header) and ExportCsv (rows). */
    private function exportCsv(SrsDeck $deck): string
    {
        $labels = $this->exportLabels();
        $writer = Writer::createFromString();
        $writer->setOutputBOM(Bom::Utf8);
        $writer->insertOne(array_values($labels));
        SrsCard::query()->where('deck_id', $deck->id)->orderBy('id')->each(function (SrsCard $card) use ($labels, $writer): void {
            $writer->insertOne((new SrsCardExporter(new Export, $labels, []))($card));
        });

        return $writer->toString();
    }

    /** @return list<array<string, string>> */
    private function dataRows(string $csv): array
    {
        $reader = Reader::fromString($csv);
        $reader->setHeaderOffset(0);

        return array_values(iterator_to_array($reader->getRecords()));
    }

    /** The header auto-mapping of ImportAction (CanImportRecords): guess list against lowercased CSV headers. */
    private static function columnMap(): array
    {
        $labels = [];
        foreach (SrsCardExporter::getColumns() as $column) {
            $labels[] = $column->getLabel();
        }
        $map = [];
        foreach (SrsCardImporter::getColumns() as $column) {
            $map[$column->getName()] = collect($labels)->first(fn (string $label): bool => in_array(Str::lower($label), $column->getGuesses(), true));
        }

        return $map;
    }

    /** @return array{successful: int, failed: int, errors: list<string>} */
    private function importCsv(string $csv): array
    {
        $map = self::columnMap();
        $this->assertNotContains(null, $map, 'Every importer column must map onto an exported header through its guesses.');
        $result = ['successful' => 0, 'failed' => 0, 'errors' => []];
        foreach ($this->dataRows($csv) as $row) {
            try {
                DB::transaction(fn () => (new SrsCardImporter(new Import, $map, []))($row));
                $result['successful']++;
            } catch (RowImportFailedException|ValidationException $exception) {
                $result['failed']++;
                $result['errors'][] = $exception->getMessage();
            }
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function tableSnapshot(string $table): array
    {
        return array_map(fn (object $row): array => (array) $row, DB::table($table)->orderBy('id')->get()->all());
    }
}
