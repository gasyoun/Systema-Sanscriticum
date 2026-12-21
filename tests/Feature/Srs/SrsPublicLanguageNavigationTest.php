<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SrsPublicLanguageNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const LINKS = [
        '/koloda' => 'Санскрит',
        '/koloda/yazyk/hindi' => 'Хинди',
        '/koloda/yazyk/vse' => 'Все',
    ];

    public static function languagePages(): array
    {
        return [
            'sanskrit' => ['/koloda'],
            'hindi' => ['/koloda/yazyk/hindi'],
            'all' => ['/koloda/yazyk/vse'],
        ];
    }

    #[DataProvider('languagePages')]
    public function test_language_choices_are_links_to_pages_with_one_current_page(string $currentPath): void
    {
        $filters = ['topic' => 'roots', 'size' => 'small', 'difficulty' => 'beginner'];
        $response = $this->get($currentPath.'?'.http_build_query($filters))->assertOk();

        $navigation = (new Crawler($response->getContent()))->filter('nav[aria-label="Язык колод"]');
        self::assertCount(1, $navigation);
        $links = $navigation->filter('a[href]');
        self::assertCount(count(self::LINKS), $links);
        self::assertCount(1, $navigation->filter('[aria-current]'));

        $index = 0;
        foreach (self::LINKS as $path => $label) {
            $link = $links->eq($index++);
            $href = (string) $link->attr('href');
            parse_str((string) parse_url($href, PHP_URL_QUERY), $linkFilters);

            self::assertSame($label, $link->text());
            self::assertSame($path, parse_url($href, PHP_URL_PATH));
            self::assertSame($filters, $linkFilters);
            self::assertSame($path === $currentPath ? 'page' : null, $link->attr('aria-current'));
            self::assertNull($link->attr('role'));
        }
    }
}
