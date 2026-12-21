<?php

declare(strict_types=1);

namespace Tests\Feature;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ArticleLayoutSocialLinksTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('articleLayoutPages')]
    public function test_footer_social_links_have_accessible_names(string $path): void
    {
        $html = $this->get($path)->assertOk()->getContent();
        $this->assertIsString($html);

        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new DOMXPath($document);

        foreach ([
            'https://vk.com/samskrtamru' => 'ВКонтакте',
            'https://t.me/rusamskrtam' => 'Telegram',
        ] as $href => $name) {
            $links = $xpath->query('//footer//a[@href="'.$href.'"]');
            $this->assertNotFalse($links);
            $this->assertCount(1, $links);
            $link = $links->item(0);
            $this->assertInstanceOf(DOMElement::class, $link);
            $this->assertSame($name, $link->getAttribute('aria-label'));
            $this->assertSame('_blank', $link->getAttribute('target'));
            $rel = explode(' ', $link->getAttribute('rel'));
            $this->assertContains('noopener', $rel);
            $this->assertContains('noreferrer', $rel);
        }
    }

    public static function articleLayoutPages(): array
    {
        return [
            'trust page' => ['/pochemu-my'],
            'public cabinet guide' => ['/help/kabinet'],
        ];
    }
}
