<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PublicDictionarySkipLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_skip_the_repeated_header_on_dictionary_pages(): void
    {
        $dictionary = Dictionary::create(['name' => 'Тестовый словарь', 'is_active' => true]);
        $word = DictionaryWord::create([
            'dictionary_id' => $dictionary->id,
            'slug' => 'skip-link-fixture',
            'iast' => 'gaja',
            'devanagari' => 'गज',
            'translation' => 'Тестовое значение',
        ]);

        foreach ([route('slovar.index'), route('slovar.show', $word->slug)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertIsString($html);
            $document = new DOMDocument;
            $this->assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
            $xpath = new DOMXPath($document);

            $links = $xpath->query('/html/body/*[1][self::a[@href="#slovar-content"]]');
            $this->assertNotFalse($links);
            $this->assertCount(1, $links);
            $this->assertSame('К содержанию', trim($links->item(0)->textContent));

            $targets = $xpath->query('//*[@id="slovar-content"]');
            $this->assertNotFalse($targets);
            $this->assertCount(1, $targets);
            $target = $targets->item(0);
            $this->assertInstanceOf(DOMElement::class, $target);
            $this->assertSame('main', $target->tagName);
            $this->assertSame('-1', $target->getAttribute('tabindex'));
        }
    }
}
