<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class GrammarGasunsNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_promo_has_a_single_main_navigation_landmark(): void
    {
        $response = $this->get('/online/grammatika-gasuns')->assertOk();
        $page = new Crawler($response->getContent());

        $main = $page->filter('main, [role="main"]');
        $this->assertCount(1, $main);
        $this->assertCount(1, $main->filter('.max-w-3xl.mx-auto.px-4.py-12'));
        $this->assertSame('Онлайн-группы грамматики санскрита с нуля', $main->filter('h1')->text());
        $this->assertCount(1, $main->filter('a[href="/docs/oferta.pdf"]'));
        $this->assertGreaterThanOrEqual(1, $page->filter('a[href="'.route('shop.materials').'"]')->count());
    }
}
