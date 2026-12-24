<?php

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class DictionaryHeadwordFallbackDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_devanagari_spellings_with_blank_iast_have_distinct_links(): void
    {
        Http::preventStrayRequests();
        config(['dictionary_seo.index_enabled' => false]);
        $dictionary = Dictionary::create(['name' => 'Синтетический словарь', 'is_active' => true]);
        foreach ([['शिव', 'Первая синтетическая статья.'], ['शिवा', 'Вторая синтетическая статья.']] as [$word, $translation]) {
            DictionaryWord::create([
                'dictionary_id' => $dictionary->id,
                'iast' => " \t ",
                'devanagari' => $word,
                'cyrillic' => 'шива',
                'slug' => 'synthetic-shiva',
                'translation' => $translation,
            ]);
        }

        $page = new Crawler($this->get('/slovar/synthetic-shiva')->assertOk()->getContent());
        $links = $page->filter('a[data-dictionary-variant]');
        $this->assertCount(2, $links);
        $first = $links->selectLink('शिव')->link()->getUri();
        $second = $links->selectLink('शिवा')->link()->getUri();
        $this->assertNotSame($first, $second);
        $this->get($first)->assertOk()->assertSee('Первая синтетическая статья.')->assertDontSee('Вторая синтетическая статья.');
        $this->get($second)->assertOk()->assertSee('Вторая синтетическая статья.')->assertDontSee('Первая синтетическая статья.');
    }
}
