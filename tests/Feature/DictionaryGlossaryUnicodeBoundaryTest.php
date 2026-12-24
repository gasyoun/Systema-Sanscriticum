<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Services\SanskritGlossary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class DictionaryGlossaryUnicodeBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_unicode_boundary_whitespace_does_not_hide_the_corpus_entry(): void
    {
        SanskritGlossary::flush();
        $fixture = __DIR__.'/../fixtures/sa_ru_glossary.fixture.json';
        $glossary = new SanskritGlossary($fixture);
        $this->app->instance(SanskritGlossary::class, $glossary);
        config(['features.slovar_enrichment' => true]);
        $dictionary = Dictionary::create(['name' => 'Synthetic corpus', 'is_active' => true]);
        $word = DictionaryWord::create([
            'dictionary_id' => $dictionary->id,
            'slug' => 'dharma',
            'iast' => 'dharma',
            'translation' => 'синтетическое определение',
        ]);
        $expected = $glossary->enrich($word);
        $this->assertNotNull($expected);

        foreach (["\u{00A0}Dharma\u{202F}", "\u{2003}/\u{00A0}Dharma\u{202F}/\u{2002}"] as $iast) {
            $word->update(['iast' => $iast]);
            $this->get('/slovar/dharma')->assertOk()
                ->assertViewHas('enrichment', $expected)
                ->assertSee('Корпусные значения')->assertSee('Darma');
        }

        foreach (["dhar\u{00A0}ma", '/dharma/sat/', "\u{202F}unattested\u{00A0}"] as $iast) {
            $word->update(['iast' => $iast]);
            $response = $this->get('/slovar/dharma')->assertOk()->assertDontSee('Корпусные значения');
            $this->assertNull($response->viewData('enrichment'));
        }
    }
}
