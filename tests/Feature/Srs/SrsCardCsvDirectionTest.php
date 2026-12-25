<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Exports\SrsCardExporter;
use App\Filament\Imports\SrsCardImporter;
use App\Models\SrsCard;
use App\Models\User;
use App\Support\StartChteniyaSrsDeck;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use League\Csv\Bom;
use League\Csv\Reader;
use League\Csv\Writer;
use Tests\TestCase;

class SrsCardCsvDirectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_exported_reverse_direction_is_recognized_on_import(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['srs.enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $deck = StartChteniyaSrsDeck::deckFor(User::factory()->create());
        $source = new SrsCard;
        $source->deck_id = $deck->id;
        $source->direction = 'back_front';
        $source->fields = ['translation' => "учение,\n\"наука\"", 'iast' => 'śāstra'];
        $source->fields = [...$source->fields, 'alt_answers' => ['знание', 'закон, правило', 'a|b']];
        $labels = [];
        foreach (SrsCardExporter::getColumns() as $column) {
            $labels[$column->getName()] = $column->getLabel();
        }
        $export = new SrsCardExporter(new Export, $labels, []);
        $writer = Writer::fromString();
        $writer->setOutputBOM(Bom::Utf8);
        $writer->insertOne(array_values($labels));
        $writer->insertOne($export($source));
        $csv = Reader::fromString($writer->toString());
        $csv->setHeaderOffset(0);
        $this->assertSame(Bom::Utf8->value, $csv->getInputBOM());
        $this->assertSame(array_values($labels), $csv->getHeader());
        $labels = $csv->getHeader();
        $row = $csv->first();
        $map = [];
        foreach (SrsCardImporter::getColumns() as $column) {
            $map[$column->getName()] = collect($labels)->first(fn ($label) => in_array(Str::lower($label), $column->getGuesses(), true));
        }
        $import = new SrsCardImporter(new Import, $map, []);
        $import($row);
        $saved = SrsCard::query()->sole();
        $this->assertSame('back_front', $saved->direction);
        $this->assertSame($source->fields['translation'], $saved->fields['translation']);
        $this->assertSame('śāstra', $saved->fields['iast']);
        $this->assertSame($source->fields['alt_answers'], $saved->fields['alt_answers'] ?? null);
    }

    public function test_old_csv_without_alternatives_still_imports(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['srs.enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $deck = StartChteniyaSrsDeck::deckFor(User::factory()->create());
        $import = new SrsCardImporter(new Import, ['deck_id' => 'deck_id', 'translation' => 'translation'], []);
        $import(['deck_id' => (string) $deck->id, 'translation' => 'учение']);
        $saved = SrsCard::query()->sole();
        $this->assertSame('учение', $saved->fields['translation']);
        $this->assertArrayNotHasKey('alt_answers', $saved->fields);
    }

    public function test_nested_alternative_is_rejected_before_save(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['srs.enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
        $deck = StartChteniyaSrsDeck::deckFor(User::factory()->create());
        $row = ['deck_id' => (string) $deck->id, 'translation' => 'учение', 'alt_answers_json' => '["a", ["b"]]'];
        $import = new SrsCardImporter(new Import, array_combine(array_keys($row), array_keys($row)), []);
        try {
            $import($row);
            $this->fail('Nested alternatives must be rejected.');
        } catch (RowImportFailedException $exception) {
            $this->assertDatabaseCount('srs_cards', 0);
        }
    }
}
