<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PromoInstructorPublicationLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_publications_with_accepted_urls_have_interactive_wrappers(): void
    {
        Http::preventStrayRequests();
        $publications = [
            ['title' => 'Учебная книга 1', 'url' => 'https://example.test/book?a=1&b=2'],
            ['title' => 'Учебная книга 2', 'url' => 'http://example.test/book'],
            ['title' => 'Учебная книга 3', 'url' => ''],
            ['title' => 'Учебная книга 4'],
            ['title' => 'Учебная книга 5', 'url' => 'urn:isbn:123'],
            ['title' => 'Учебная книга 6', 'url' => '/not-confirmed'],
        ];
        LandingPage::create([
            'title' => 'Учебная страница преподавателя',
            'slug' => 'instructor-publications-fixture',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'instructor_block',
                'data' => ['name' => 'Учебный преподаватель', 'role' => 'Преподаватель', 'publications' => $publications],
            ]],
        ]);
        $response = $this->get(route('promo.show', 'instructor-publications-fixture'))->assertOk();
        $page = new Crawler($response->getContent());
        foreach ($publications as $index => $publication) {
            $heading = $page->filterXPath('//h4[normalize-space(.)="'.$publication['title'].'"]');
            $this->assertCount(1, $heading);
            $wrapper = $heading->ancestors()->reduce(fn (Crawler $node) => in_array('items-start', explode(' ', $node->attr('class') ?? ''), true))->first();
            if ($index < 2) {
                $this->assertSame('a', $wrapper->nodeName());
                $this->assertSame($publication['url'], $wrapper->attr('href'));
                $this->assertSame('_blank', $wrapper->attr('target'));
                $this->assertSame('noopener noreferrer', $wrapper->attr('rel'));
            } else {
                $this->assertSame('div', $wrapper->nodeName());
                $this->assertNull($wrapper->attr('href'));
                $this->assertNotContains('cursor-pointer', explode(' ', $wrapper->attr('class')));
            }
        }
    }
}
