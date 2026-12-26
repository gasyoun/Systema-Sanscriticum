<?php

namespace Tests\Feature;

use App\Http\Controllers\PublicCabinetGuideController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicCabinetGuideMainLandmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_inert_populated_guide_is_in_the_main_landmark(): void
    {
        $page = $this->guidePage('<h2>Synthetic guide</h2><p>Fixture only.</p>');
        $this->assertCount(1, $page->filter('main article.student-guide h2'));
        $this->assertSame('Synthetic guide', $page->filter('main article.student-guide h2')->text());
    }

    public function test_unavailable_guide_keeps_the_fallback_in_main(): void
    {
        $page = $this->guidePage(null);
        $this->assertCount(0, $page->filter('main article.student-guide'));
        $this->assertStringContainsString('Руководство временно недоступно', $page->filter('main')->text());
    }

    private function guidePage(?string $html): Crawler
    {
        Http::preventStrayRequests();
        $this->partialMock(PublicCabinetGuideController::class, function ($mock) use ($html): void {
            $mock->shouldReceive('show')->once()->andReturnUsing(
                fn () => view('help.cabinet-guide', ['html' => $html, 'botPathLine' => ''])
            );
        });
        $response = $this->get('/help/kabinet')->assertOk();
        $this->assertGuest();
        $page = new Crawler($response->getContent());
        $this->assertCount(1, $page->filter('main'));
        $this->assertCount(1, $page->filter('main h1'));
        $this->assertCount(0, $page->filter('main main'));
        $this->assertCount(1, $page->filter('.article-page > footer'));
        $this->assertCount(0, $page->filter('main footer'));

        return $page;
    }
}
