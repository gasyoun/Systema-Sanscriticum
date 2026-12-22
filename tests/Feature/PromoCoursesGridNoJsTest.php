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
}
