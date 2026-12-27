<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Imports\DictionaryWordImporter;
use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Models\User;
use App\Support\Roles;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use League\Csv\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DictionaryWordImportTranslationValidationTest extends TestCase
{
    use RefreshDatabase;

    public static function blankTranslations(): array
    {
        return [
            'empty cell' => ['', ''],
            'whitespace cell' => ['"   "', '   '],
        ];
    }

    #[DataProvider('blankTranslations')]
    public function test_blank_translation_is_a_row_validation_error_without_failing_the_csv_job(string $csvCell, string $rawCell): void
    {
        Http::preventStrayRequests();
        Bus::fake();
        Event::fake();
        Queue::fake();
        Mail::fake();
        Notification::fake();

        $user = User::factory()->create(['role' => Roles::ADMIN]);
        $dictionary = Dictionary::create(['name' => 'Учебный словарь']);

        $reader = Reader::createFromString(<<<CSV
            dictionary_id,devanagari,iast,translation
            {$dictionary->id},धर्म,dharma,Учебное значение
            {$dictionary->id},,fixture-empty,{$csvCell}
            {$dictionary->id},शून्य,śūnya,0
            CSV);
        $reader->setHeaderOffset(0);
        $rows = iterator_to_array($reader->getRecords(), false);
        $import = Import::create([
            'importer' => DictionaryWordImporter::class,
            'file_name' => 'fixture.csv',
            'file_path' => 'fixture.csv',
            'total_rows' => count($rows),
            'user_id' => $user->id,
        ]);

        (new ImportCsv($import, $rows, [
            'dictionary_id' => 'dictionary_id',
            'devanagari' => 'devanagari',
            'iast' => 'iast',
            'translation' => 'translation',
        ]))->handle();

        $this->assertDatabaseCount('dictionary_words', 2);
        $this->assertSame([
            'dharma' => 'Учебное значение',
            'śūnya' => '0',
        ], DictionaryWord::query()->where('dictionary_id', $dictionary->id)->orderBy('id')->pluck('translation', 'iast')->all());
        $this->assertSame(['धर्म', 'शून्य'], DictionaryWord::query()->orderBy('id')->pluck('devanagari')->all());
        $this->assertSame(3, $import->processed_rows);
        $this->assertSame(2, $import->successful_rows);

        $failedRow = $import->failedRows()->sole();
        $this->assertSame('fixture-empty', $failedRow->data['iast']);
        $this->assertSame($rawCell, $failedRow->data['translation']);
        $this->assertStringContainsString('перевод / значение', mb_strtolower((string) $failedRow->validation_error));
    }
}
