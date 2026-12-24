<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Filament\Imports\SrsCardImporter;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use League\Csv\Reader;
use Tests\TestCase;

class SrsCsvDirectionImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['srs.enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));
    }

    private function deck(): SrsDeck
    {
        $type = SrsNoteType::create([
            'key' => 'sanskrit_csv_direction',
            'name' => 'Санскрит',
            'language' => 'sa',
            'fields' => ['iast', 'translation'],
        ]);

        return SrsDeck::create([
            'note_type_id' => $type->id,
            'name' => 'Учебный CSV',
            'slug' => 'synthetic-csv-directions',
            'language' => 'sa',
            'visibility' => 'system',
        ]);
    }

    private function importer(bool $mapDirection = true): SrsCardImporter
    {
        $map = ['deck_id' => 'deck_id', 'iast' => 'iast', 'translation' => 'translation'];

        if ($mapDirection) {
            $map['direction'] = 'direction';
        }

        return new SrsCardImporter(new Import, $map, []);
    }

    public function test_blank_optional_csv_direction_uses_the_default(): void
    {
        $deck = $this->deck();
        $reader = Reader::fromString(<<<CSV
            deck_id,iast,translation,direction
            {$deck->id},namas,поклон,
            {$deck->id},dharma,долг,"   "
            {$deck->id},yoga,практика,back_front
            CSV);
        $reader->setHeaderOffset(0);
        $importer = $this->importer();

        foreach ($reader->getRecords() as $row) {
            $importer($row);
        }

        ($this->importer(mapDirection: false))([
            'deck_id' => (string) $deck->id,
            'iast' => 'śānti',
            'translation' => 'покой',
        ]);

        $this->assertSame(
            [
                ['namas', 'поклон', 'front_back'],
                ['dharma', 'долг', 'front_back'],
                ['yoga', 'практика', 'back_front'],
                ['śānti', 'покой', 'front_back'],
            ],
            $deck->cards()->orderBy('id')->get()->map(static fn (SrsCard $card): array => [
                $card->fields['iast'],
                $card->fields['translation'],
                $card->direction,
            ])->all(),
        );
    }

    public function test_nonempty_invalid_csv_direction_is_rejected(): void
    {
        $deck = $this->deck();

        try {
            ($this->importer())([
                'deck_id' => (string) $deck->id,
                'iast' => 'karma',
                'translation' => 'дело',
                'direction' => 'reverse',
            ]);

            $this->fail('A non-empty invalid direction must not be imported.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('direction', $exception->errors());
        }

        $this->assertFalse($deck->cards()->exists());
    }
}
