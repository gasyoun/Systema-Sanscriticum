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

    public function test_malformed_corpus_metadata_cannot_break_word_page_or_invent_empty_gloss_card(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-glossary-shape-');
        $this->assertIsString($path);
        SanskritGlossary::flush();
        try {
            file_put_contents($path, json_encode(['entries' => [
                'dharma' => ['g' => ['синтетическая глосса', ['invalid'], 5], 'pos' => ['invalid'], 'n' => ['invalid'], 'slp1' => ['invalid']],
                'karma' => ['g' => [['invalid'], 5, null], 'pos' => 'NOUN', 'n' => 3, 'slp1' => 'karma'],
                'yoga' => ['g' => 'синтетическая строка', 'pos' => 'noun', 'n' => '3', 'slp1' => 'yoga'],
                'agni' => ['g' => ['первая синтетическая', 'вторая синтетическая'], 'pos' => 'NOUN', 'n' => 4, 'slp1' => 'agni'],
            ]], JSON_THROW_ON_ERROR));
            $glossary = new SanskritGlossary($path);
            $this->app->instance(SanskritGlossary::class, $glossary);
            config(['features.slovar_enrichment' => true, 'cache.default' => 'array']);
            $dictionary = Dictionary::create(['name' => 'Синтетический словарь', 'is_active' => true]);
            $words = [];
            foreach (['dharma', 'karma', 'yoga', 'agni'] as $iast) {
                $words[$iast] = DictionaryWord::create([
                    'dictionary_id' => $dictionary->id,
                    'iast' => $iast,
                    'translation' => 'синтетическое словарное толкование',
                ]);
            }

            $mixed = $this->get('/slovar/dharma')->assertOk()
                ->assertSee('Корпусные значения')->assertSee('синтетическая глосса')
                ->assertSee('синтетическое словарное толкование')
                ->assertDontSee(' · SLP1:')->assertDontSee('text-emerald-400/80 shrink-0', false)
                ->assertSee('MWScan/2020/web/webtc/indexcaller.php?key=Darma&amp;', false)
                ->assertSee('PWGScan/2020/web/webtc/indexcaller.php?key=Darma&amp;', false);
            $this->assertSame([
                'glosses' => ['синтетическая глосса'], 'pos_raw' => null, 'pos_label' => null, 'freq' => 0, 'slp1' => null,
            ], $glossary->enrich($words['dharma']));
            $this->assertStringContainsString('синтетическая глосса', $this->definedTermDescription($mixed->getContent()));

            $noGloss = $this->get('/slovar/karma')->assertOk()
                ->assertDontSee('Корпусные значения')->assertSee('синтетическое словарное толкование')
                ->assertSee('MWScan/2020/web/webtc/indexcaller.php?key=karma&amp;', false);
            $this->assertNull($glossary->enrich($words['karma']));
            $this->assertSame('синтетическое словарное толкование', $this->definedTermDescription($noGloss->getContent()));

            $this->get('/slovar/yoga')->assertOk()->assertSee('синтетическая строка')->assertSee('встречаемость: 3');
            $this->assertSame([
                'glosses' => ['синтетическая строка'], 'pos_raw' => 'noun', 'pos_label' => 'сущ.', 'freq' => 3, 'slp1' => 'yoga',
            ], $glossary->enrich($words['yoga']));
            $valid = $this->get('/slovar/agni')->assertOk()->assertSee('первая синтетическая')->assertSee('вторая синтетическая');
            $this->assertStringContainsString('первая синтетическая, вторая синтетическая', $this->definedTermDescription($valid->getContent()));
            $this->assertSame([
                'glosses' => ['первая синтетическая', 'вторая синтетическая'], 'pos_raw' => 'NOUN', 'pos_label' => 'сущ.', 'freq' => 4, 'slp1' => 'agni',
            ], $glossary->enrich($words['agni']));
        } finally {
            unlink($path);
            SanskritGlossary::flush();
        }
    }

    private function definedTermDescription(string $html): string
    {
        preg_match_all('/<script type="application\/ld\+json">\s*(.*?)\s*<\/script>/s', $html, $matches);
        foreach ($matches[1] as $json) {
            $term = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (($term['@type'] ?? null) === 'DefinedTerm') {
                return (string) $term['description'];
            }
        }
        $this->fail('Missing DefinedTerm JSON-LD');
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
