<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Services\SanskritGlossary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DictionaryGlossaryPosLabelTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('posCases')]
    public function test_dictionary_shows_recognized_pos_labels_regardless_of_feed_case(string $pos, ?string $label): void
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-glossary-pos-');
        $this->assertIsString($path);
        SanskritGlossary::flush();
        try {
            file_put_contents($path, json_encode(['entries' => [
                'dharma' => ['g' => ['синтетическая глосса'], 'pos' => $pos, 'n' => 3, 'slp1' => 'Darma'],
            ]], JSON_THROW_ON_ERROR));
            $glossary = new SanskritGlossary($path);
            $this->app->instance(SanskritGlossary::class, $glossary);
            config(['features.slovar_enrichment' => true]);

            $dictionary = Dictionary::create(['name' => 'Синтетический словарь', 'is_active' => true]);
            $word = DictionaryWord::create([
                'dictionary_id' => $dictionary->id,
                'iast' => 'dharma',
                'translation' => 'синтетическое словарное толкование',
            ]);

            $response = $this->get('/slovar/dharma')->assertOk()
                ->assertSee('Корпусные значения')
                ->assertSee('синтетическая глосса')
                ->assertSee('синтетическое словарное толкование')
                ->assertSee('MWScan/2020/web/webtc/indexcaller.php?key=Darma&amp;', false)
                ->assertSee('PWGScan/2020/web/webtc/indexcaller.php?key=Darma&amp;', false);

            if ($label === null) {
                $response->assertDontSee('text-emerald-400/80 shrink-0', false);
            } else {
                $response->assertSee('text-emerald-400/80 shrink-0">'.$label.'</span>', false);
            }

            $this->assertSame($pos, $glossary->enrich($word)['pos_raw']);
        } finally {
            unlink($path);
            SanskritGlossary::flush();
        }
    }

    /** @return array<string, array{string, ?string}> */
    public static function posCases(): array
    {
        return [
            'legacy noun' => ['noun', 'сущ.'],
            'canonical noun' => ['NOUN', 'сущ.'],
            'legacy verb' => ['verb', 'глаг.'],
            'canonical verb' => ['VERB', 'глаг.'],
            'unknown code' => ['ind', null],
        ];
    }
}
