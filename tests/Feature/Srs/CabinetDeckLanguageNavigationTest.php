<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CabinetDeckLanguageNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const LINKS = ['sa' => 'Санскрит', 'hi' => 'Хинди', 'all' => 'Все'];

    public static function languages(): array
    {
        return [
            'default' => ['sa', []],
            'explicit Sanskrit' => ['sa', ['lang' => 'sa']],
            'Hindi' => ['hi', ['lang' => 'hi']],
            'all' => ['all', ['lang' => 'all']],
        ];
    }

    #[DataProvider('languages')]
    public function test_languages_are_page_links_with_the_filters_and_one_current_page(string $language, array $input): void
    {
        Http::preventStrayRequests();
        $filters = ['topic' => 'roots', 'size' => 'small', 'difficulty' => 'beginner'];
        $response = $this->actingAs(User::factory()->create())
            ->get('/dvaram/koloda?'.http_build_query($filters + $input))
            ->assertOk();

        $navigation = (new Crawler($response->getContent()))->filter('nav[aria-label="Язык колод"]');
        self::assertCount(1, $navigation);
        self::assertCount(1, $navigation->filter('[aria-current]'));
        self::assertCount(0, $navigation->filter('[role="tab"], [role="tablist"], [aria-selected]'));
        $links = $navigation->filter('a[href]');
        self::assertCount(count(self::LINKS), $links);
        $i = 0;
        foreach (self::LINKS as $code => $label) {
            $link = $links->eq($i++);
            $href = (string) $link->attr('href');
            parse_str((string) parse_url($href, PHP_URL_QUERY), $query);

            self::assertSame($label, $link->text());
            self::assertSame('/dvaram/koloda', parse_url($href, PHP_URL_PATH));
            self::assertSame($filters + ($code === 'sa' ? [] : ['lang' => $code]), $query);
            self::assertSame($code === $language ? 'page' : null, $link->attr('aria-current'));
        }
        $this->assertDatabaseCount('activity_events', 0);
        $this->assertDatabaseCount('srs_review_logs', 0);
    }

    public function test_malformed_language_array_falls_back_to_default(): void
    {
        Http::preventStrayRequests();
        $response = $this->actingAs(User::factory()->create())
            ->get('/dvaram/koloda?'.http_build_query(['lang' => ['hi']]))
            ->assertOk();

        $navigation = (new Crawler($response->getContent()))->filter('nav[aria-label="Язык колод"]');
        self::assertCount(1, $navigation);
        self::assertSame('page', $navigation->filter('a[href]')->eq(0)->attr('aria-current'));
    }
}
