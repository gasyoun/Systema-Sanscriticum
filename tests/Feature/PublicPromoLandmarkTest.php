<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicPromoLandmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_built_promo_page_places_content_in_one_main_landmark_for_guests(): void
    {
        $page = LandingPage::create([
            'slug' => 'synthetic-promo-landmark',
            'title' => 'Синтетический лендинг',
            'is_active' => true,
            'content' => [[
                'type' => 'audience_block',
                'data' => [
                    'title' => 'Кому подходит синтетический курс',
                    'items' => [['title' => 'Синтетическая аудитория']],
                ],
            ]],
        ]);

        $response = $this->get(route('promo.show', $page->slug))->assertOk();
        $html = new Crawler($response->getContent());

        $this->assertCount(1, $html->filter('main, [role="main"]'));
        $main = $html->filter('body > main.builder-sections');
        $this->assertCount(1, $main);
        $this->assertSame('Кому подходит синтетический курс', $main->filter('section h2')->text());
        $this->assertCount(1, $html->filter('body > header'));
        $this->assertCount(1, $html->filter('body > footer'));
    }
}
