<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Support\CdslLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class SlovarCdslLinkContextTest extends TestCase
{
    use RefreshDatabase;

    private const HINT = 'slovar-cdsl-new-tab-hint';

    public function test_both_dictionary_links_describe_their_new_tab(): void
    {
        $word = $this->word('yoga', 'йога');
        $html = $this->get(route('slovar.show', $word->slug))->assertOk()->getContent();
        $page = new Crawler($html);
        $hint = $page->filter('#'.self::HINT);
        $links = $page->filter('a[href^="https://www.sanskrit-lexicon.uni-koeln.de/"]');

        $this->assertCount(1, $hint);
        $this->assertSame('Ссылки открываются в новой вкладке.', $hint->text());
        $this->assertNull($hint->attr('hidden'));
        $this->assertCount(2, $links);

        foreach (CdslLinks::forIast('yoga') as $index => $destination) {
            $link = $links->eq($index);
            $this->assertSame($destination['url'], $link->attr('href'));
            $this->assertSame($destination['label'], $link->text());
            $this->assertSame('_blank', $link->attr('target'));
            $this->assertSame('nofollow noopener', $link->attr('rel'));
            $this->assertSame(self::HINT, $link->attr('aria-describedby'));
        }
    }

    public function test_no_hint_is_rendered_without_external_dictionary_links(): void
    {
        $word = $this->word(null, 'атман');
        $html = $this->get(route('slovar.show', $word->slug))->assertOk()->getContent();
        $page = new Crawler($html);

        $this->assertCount(0, $page->filter('#'.self::HINT));
        $this->assertCount(0, $page->filter('a[aria-describedby="'.self::HINT.'"]'));
    }

    private function word(?string $iast, string $cyrillic): DictionaryWord
    {
        $dictionary = Dictionary::create(['name' => 'Синтетический словарь', 'is_active' => true]);

        return DictionaryWord::create([
            'dictionary_id' => $dictionary->id,
            'iast' => $iast,
            'cyrillic' => $cyrillic,
            'translation' => 'Учебный пример.',
        ]);
    }
}
