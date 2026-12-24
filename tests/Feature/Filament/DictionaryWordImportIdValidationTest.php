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
use Tests\TestCase;

class DictionaryWordImportIdValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dictionary_word_csv_does_not_convert_a_malformed_id_to_another_dictionary(): void
    {
        Http::preventStrayRequests();
        Bus::fake();
        Event::fake();
        Queue::fake();
        Mail::fake();
        Notification::fake();

        $user = User::factory()->create(['role' => Roles::ADMIN]);
        Dictionary::forceCreate(['id' => 41, 'name' => 'Учебный словарь А']);
        Dictionary::forceCreate(['id' => 412, 'name' => 'Учебный словарь Б']);

        // A decimal comma in a quoted cell is not the integer ID 412.
        // Padded digits and an integral spreadsheet decimal were accepted before.
        $reader = Reader::createFromString(<<<'CSV'
            dictionary_id,iast,translation
            41,fixture-basic,Первое учебное значение
            " 412 ",fixture-spaced,Второе учебное значение
            000412,fixture-padded,Третье учебное значение
            412.00,fixture-decimal,Четвёртое учебное значение
            +412,fixture-plus,Пятое учебное значение
            "41,2",fixture-ambiguous,Не должно быть добавлено
            "412 (копия)",fixture-text,Не должно быть добавлено
            ,fixture-missing,Не должно быть добавлено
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
            'iast' => 'iast',
            'translation' => 'translation',
        ]))->handle();

        $this->assertSame([
            'fixture-basic' => 41,
            'fixture-spaced' => 412,
            'fixture-padded' => 412,
            'fixture-decimal' => 412,
            'fixture-plus' => 412,
        ], DictionaryWord::query()->orderBy('id')->pluck('dictionary_id', 'iast')->all());
        $this->assertSame(8, $import->processed_rows);
        $this->assertSame(5, $import->successful_rows);
        $failedRows = $import->failedRows()->orderBy('id')->get();
        $this->assertSame(['fixture-ambiguous', 'fixture-text', 'fixture-missing'], $failedRows->pluck('data.iast')->all());
        $this->assertSame(['41,2', '412 (копия)', ''], $failedRows->pluck('data.dictionary_id')->all());
        foreach ($failedRows as $row) {
            $this->assertNotEmpty($row->validation_error);
        }
    }
}
