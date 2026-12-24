<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicHomeworkFaqOpenGraphTest extends TestCase
{
    use RefreshDatabase;

    public function test_homework_faq_share_metadata_identifies_the_actual_page(): void
    {
        $page = $this->page();
        $title = $page->filter('head meta[property="og:title"]');
        $description = $page->filter('head meta[property="og:description"]');
        $this->assertCount(1, $title);
        $this->assertCount(1, $description);
        $this->assertSame('Как сдавать домашние задания — FAQ', $title->attr('content'));
        $this->assertSame($page->filter('head meta[name="description"]')->attr('content'), $description->attr('content'));
    }

    public function test_homework_instructions_are_in_one_main_landmark(): void
    {
        $page = $this->page();
        $this->assertCount(1, $page->filter('main'));
        $this->assertCount(1, $page->filter('main h1'));
        $this->assertSame('Как сдавать домашние задания', $page->filter('main h1')->text());
        $this->assertCount(0, $page->filter('main main'));
        $this->assertCount(1, $page->filter('.article-page > footer'));
        $this->assertCount(0, $page->filter('main footer'));
        $this->assertCount(1, $page->filter('main table caption'));
    }

    private function page(): Crawler
    {
        Http::preventStrayRequests();
        $response = $this->get('/faq/dz')->assertOk();
        $this->assertGuest();

        return new Crawler($response->getContent());
    }
}
