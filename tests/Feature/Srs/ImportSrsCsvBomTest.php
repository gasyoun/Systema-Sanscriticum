<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\DictionaryWord;
use App\Models\SrsCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ImportSrsCsvBomTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('importersAndHeaders')]
    public function test_csv_header_preserves_first_column_and_quoted_data(string $command, string $header): void
    {
        Storage::fake('public');
        $directory = storage_path('framework/testing/srs-bom-'.uniqid());
        $this->assertTrue(mkdir($directory, 0700, true));
        try {
            $columns = ['devanagari' => 'devanagari', 'iast' => 'iast', 'translation' => 'translation'];
            file_put_contents($directory.'/manifest.json', json_encode([
                'course_id' => 'SYNTHETICBOM',
                'course_name' => 'Synthetic BOM fixture',
                'language' => 'hi',
                'columns' => $columns,
                'levels' => [['index' => 1, 'name' => 'Synthetic Level', 'file' => 'level_01.csv']],
            ], JSON_THROW_ON_ERROR));
            file_put_contents($directory.'/level_01.csv', $header."\r\nपानी,pānī,\"вода, питьё\"\r\n");

            $this->artisan($command, ['path' => $directory])->assertSuccessful();
            $word = DictionaryWord::where('iast', 'pānī')->sole();
            $this->assertSame('पानी', $word->devanagari);
            $this->assertSame('вода, питьё', $word->translation);
            $card = SrsCard::where('source_word_id', $word->id)->sole();
            $this->assertSame(['devanagari' => 'पानी', 'iast' => 'pānī', 'translation' => 'вода, питьё'], $card->fields);
            $this->assertSame('front_back', $card->direction);
        } finally {
            @unlink($directory.'/manifest.json');
            @unlink($directory.'/level_01.csv');
            @rmdir($directory);
        }
    }

    public static function importersAndHeaders(): array
    {
        $cases = [];
        foreach (['anki', 'memrise'] as $importer) {
            foreach ([
                'plain' => 'devanagari,iast,translation',
                'BOM' => "\xEF\xBB\xBFdevanagari,iast,translation",
                'BOM quoted first header' => "\xEF\xBB\xBF\"devanagari\",iast,translation",
            ] as $label => $header) {
                $cases[$importer.' '.$label] = ['srs:import-'.$importer, $header];
            }
        }

        return $cases;
    }
}
