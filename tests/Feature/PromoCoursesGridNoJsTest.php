<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PromoCoursesGridNoJsTest extends TestCase
{
    use RefreshDatabase;

    public function test_listed_course_links_are_present_without_javascript(): void
    {
        $index = LandingPage::create([
            'title' => 'Fixture index', 'slug' => 'audit-grid-index',
            'is_active' => true, 'is_listed' => false,
            'content' => [['type' => 'courses_grid', 'data' => ['title' => 'Fixture courses', 'limit' => 2]]],
        ]);
        foreach ([
            ['audit-grid-a', true, true], ['audit-grid-b', true, true], ['audit-grid-c', true, true],
            ['audit-grid-inactive', false, true], ['audit-grid-unlisted', true, false],
        ] as [$slug, $active, $listed]) {
            LandingPage::create(['title' => $slug, 'slug' => $slug, 'is_active' => $active, 'is_listed' => $listed]);
        }
        $response = $this->get(route('promo.show', $index->slug))->assertOk();
        $cards = (new Crawler($response->getContent()))->filterXPath('//div[starts-with(@x-show,"Math.ceil")]');
        $this->assertCount(3, $cards);
        $hrefs = $cards->each(function (Crawler $card): string {
            $this->assertStringNotContainsString('display: none', $card->attr('style') ?? '');
            $this->assertNull($card->attr('x-init'));

            return $card->filter('a')->attr('href');
        });
        $this->assertEqualsCanonicalizing(array_map(fn ($slug) => url('/audit-grid-'.$slug), ['a', 'b', 'c']), $hrefs);
    }

    public function test_course_grid_normalizes_invalid_page_sizes_without_losing_links(): void
    {
        $slugs = [];
        foreach (range(1, 8) as $number) {
            $slug = 'page-size-card-'.$number;
            $slugs[] = $slug;
            LandingPage::create([
                'title' => 'Синтетический курс '.$number,
                'slug' => $slug,
                'is_active' => true,
                'is_listed' => true,
            ]);
        }

        foreach ([
            [0, 6], ['0', 6], [-3, 6], ['0.5', 6], [2.5, 6],
            ['not-a-number', 6], ['1e1000', 6],
            [null, 6], [1, 1], ['03', 3], ['6.0', 6], [99, 24],
        ] as $number => [$limit, $expected]) {
            $page = LandingPage::create([
                'title' => 'Синтетическая сетка',
                'slug' => 'page-size-grid-'.$number,
                'is_active' => true,
                'is_listed' => false,
                'content' => [[
                    'type' => 'courses_grid',
                    'data' => ['title' => 'Курсы', 'limit' => $limit],
                ]],
            ]);

            $response = $this->get(route('promo.show', $page->slug))->assertOk();
            $crawler = new Crawler($response->getContent());
            $grid = $crawler->filterXPath('//div[contains(@x-data,"get totalPages()")]');
            $this->assertCount(1, $grid);
            $this->assertMatchesRegularExpression('/\bperPage:\s*'.$expected.'\s*,/', $grid->attr('x-data'));
            $cards = $grid->filterXPath('.//div[starts-with(@x-show,"Math.ceil")]');
            $this->assertCount(8, $cards);
            $hrefs = $cards->each(fn (Crawler $card): string => $card->filter('a')->attr('href'));
            $this->assertEqualsCanonicalizing(array_map(fn ($slug) => url('/'.$slug), $slugs), $hrefs);
        }
    }
}
