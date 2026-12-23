<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Exports\SrsCardExporter;
use App\Filament\Imports\SrsCardImporter;
use App\Models\SrsCard;
use App\Models\User;
use App\Support\StartChteniyaSrsDeck;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SrsCardCsvDirectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_exported_reverse_direction_is_recognized_on_import(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $deck = StartChteniyaSrsDeck::deckFor(User::factory()->create());
        $source = new SrsCard;
        $source->deck_id = $deck->id;
        $source->direction = 'back_front';
        $source->fields = ['translation' => 'наука'];
        $labels = [];
        foreach (SrsCardExporter::getColumns() as $column) {
            $labels[$column->getName()] = $column->getLabel();
        }
        $export = new SrsCardExporter(new Export, $labels, []);
        $row = array_combine($labels, $export($source));
        $map = [];
        foreach (SrsCardImporter::getColumns() as $column) {
            $map[$column->getName()] = collect($labels)->first(fn ($label) => in_array(Str::lower($label), $column->getGuesses(), true));
        }
        $import = new SrsCardImporter(new Import, $map, []);
        $import($row);
        $this->assertSame('back_front', SrsCard::query()->sole()->direction);
    }
}
