<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicPrivacyLandmarkOpenGraphTest extends TestCase
{
    use RefreshDatabase;

    public function test_privacy_share_metadata_identifies_the_actual_page(): void
    {
        $page = $this->page();
        $title = $page->filter('head meta[property="og:title"]');
        $description = $page->filter('head meta[property="og:description"]');
        $this->assertCount(1, $title);
        $this->assertCount(1, $description);
        $this->assertSame('Политика конфиденциальности | samskrte.ru', $title->attr('content'));
        $this->assertSame($page->filter('head meta[name="description"]')->attr('content'), $description->attr('content'));
    }

    public function test_privacy_content_is_in_one_main_landmark(): void
    {
        $page = $this->page();
        $this->assertCount(1, $page->filter('main'));
        $this->assertCount(1, $page->filter('main h1'));
        $this->assertSame('Политика конфиденциальности', $page->filter('main h1')->text());
        $this->assertCount(0, $page->filter('main main'));
        $this->assertCount(1, $page->filter('.article-page > footer'));
        $this->assertCount(0, $page->filter('main footer'));
    }

    private function page(): Crawler
    {
        Http::preventStrayRequests();
        $response = $this->get('/privacy')->assertOk();
        $this->assertGuest();

        return new Crawler($response->getContent());
    }
}
