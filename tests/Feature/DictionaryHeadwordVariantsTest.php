<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class DictionaryHeadwordVariantsTest extends TestCase
{
    use RefreshDatabase;

    public function test_colliding_legacy_slug_offers_distinct_spellings_and_preserves_equivalent_iast(): void
    {
        Http::preventStrayRequests();
        config(['dictionary_seo.index_enabled' => false]);
        $firstDict = Dictionary::create(['name' => 'Словарь 1', 'is_active' => true]);
        $secondDict = Dictionary::create(['name' => 'Словарь 2', 'is_active' => true]);
        $prefix = $this->word($firstDict, '/a-/', 'अ॰', 'Отрицательная приставка.');
        $vowel = $this->word($firstDict, '/ā/', 'आ', 'Долгая гласная: отдельно от отрицательной приставки.');
        $equivalent = $this->word($secondDict, "a\u{0304}", 'आ', 'Долгое а.');
        $this->assertSame(['a', 'a', 'a'], [$prefix->slug, $vowel->slug, $equivalent->slug]);

        $choices = $this->get('/slovar/a')->assertOk()
            ->assertDontSee('"@type":"DefinedTerm"', false)
            ->assertSee('name="robots" content="noindex, follow"', false);
        $dom = new Crawler($choices->getContent());
        $links = $dom->filter('a[data-dictionary-variant]');
        $this->assertCount(2, $links);
        $prefixLink = $links->selectLink('/a-/')->link()->getUri();
        $vowelLink = $links->selectLink('/ā/')->link()->getUri();
        $this->assertNotSame($prefixLink, $vowelLink);
        $this->assertCount(1, $dom->filter('#dictionary-entry-'.$equivalent->id));

        $this->get($prefixLink)->assertOk()
            ->assertSee('Отрицательная приставка.')
            ->assertDontSee('Долгое а.');

        $definition = $this->get($vowelLink)->assertOk()
            ->assertSee('Долгая гласная: отдельно от отрицательной приставки.')
            ->assertSee('Долгое а.')
            ->assertDontSee('Отрицательная приставка.')
            ->assertSee('rel="canonical" href="'.$vowelLink.'"', false);
        $definition->assertSee('"@type":"DefinedTerm"', false);
        $sourceLink = $dom->filter('#dictionary-entry-'.$equivalent->id.' a')->link()->getUri();
        $fragment = (string) parse_url($sourceLink, PHP_URL_FRAGMENT);
        $this->assertNotSame('', $fragment);
        $this->assertSame($vowelLink, explode('#', $sourceLink, 2)[0]);
        $this->assertCount(1, (new Crawler($definition->getContent()))->filter('#'.$fragment));

        parse_str((string) parse_url($definition->viewData('cdslLinks')[0]['url'], PHP_URL_QUERY), $params);
        $this->assertSame('A', $params['key']);
    }

    public function test_ambiguous_urls_never_include_inactive_dictionaries_or_unknown_variants(): void
    {
        Http::preventStrayRequests();
        $visible = Dictionary::create(['name' => 'Открытый словарь', 'is_active' => true]);
        $hidden = Dictionary::create(['name' => 'Выключенный словарь', 'is_active' => false]);
        $this->word($visible, 'abala', 'अबल', 'Слабый, без силы.');
        $this->word($hidden, 'abalā', 'अबला', 'Толкование выключенного словаря.');

        $this->get('/slovar/abala')->assertOk()
            ->assertSee('Слабый, без силы.')
            ->assertDontSee('Выключенный словарь')
            ->assertSee('"@type":"DefinedTerm"', false);
        $this->get('/slovar/abala/forma/'.str_repeat('f', 20))->assertNotFound();
    }

    public function test_saved_variant_returns_to_the_legacy_article_when_the_other_spelling_is_removed(): void
    {
        Http::preventStrayRequests();
        $available = Dictionary::create(['name' => 'Открытый словарь', 'is_active' => true]);
        $alternate = Dictionary::create(['name' => 'Второй словарь', 'is_active' => true]);
        $retained = $this->word($available, 'abala', 'अबल', 'Слабый, без силы.');
        $this->word($alternate, 'abalā', 'अबला', 'Женщина, другое слово.');

        $choices = new Crawler($this->get('/slovar/abala')->assertOk()->getContent());
        $original = $choices->selectLink('abala')->link()->getUri();
        $removed = $choices->selectLink('abalā')->link()->getUri();
        $savedSource = $choices->filter('#dictionary-entry-'.$retained->id.' a')->link()->getUri();
        [$sourceUrl, $fragment] = explode('#', $savedSource, 2);
        $this->assertSame($original, $sourceUrl);
        $this->assertSame('variant-entry-'.$retained->id, $fragment);

        $variant = $this->get($sourceUrl)->assertOk()->assertDontSee('Женщина, другое слово.');
        $this->assertCount(1, (new Crawler($variant->getContent()))->filter('#'.$fragment));

        $alternate->update(['is_active' => false]);
        $this->get($sourceUrl)->assertRedirect(route('slovar.show', 'abala'));
        $this->get($removed)->assertNotFound();

        $canonical = $this->get(route('slovar.show', 'abala'))->assertOk();
        $anchor = (new Crawler($canonical->getContent()))->filter('#'.$fragment);
        $this->assertCount(1, $anchor);
        $this->assertSame($retained->translation, $anchor->text());
    }

    private function word(Dictionary $dictionary, string $iast, string $devanagari, string $translation): DictionaryWord
    {
        return DictionaryWord::create([
            'dictionary_id' => $dictionary->id,
            'iast' => $iast,
            'devanagari' => $devanagari,
            'translation' => $translation,
        ]);
    }
}
