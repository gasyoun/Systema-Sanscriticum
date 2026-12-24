<?php

namespace Tests\Feature;

use App\Http\Controllers\DocController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicDocumentOpenGraphTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_share_metadata_uses_its_own_escaped_title(): void
    {
        Http::preventStrayRequests();
        $titles = [
            'synthetic-doc' => 'Синтетический документ «А» & "Б" <В>',
            'synthetic-other' => 'Другой синтетический документ',
        ];
        $this->partialMock(DocController::class, function ($mock) use ($titles): void {
            foreach ($titles as $slug => $title) {
                $mock->shouldReceive('show')->once()->with($slug)->andReturnUsing(
                    fn () => view('docs.show', ['slug' => $slug, 'title' => $title])
                );
            }
        });
        foreach ($titles as $slug => $title) {
            $response = $this->get('/dokumenty/'.$slug)->assertOk();
            $this->assertGuest();
            $page = new Crawler($response->getContent());
            $ogTitle = $page->filter('head meta[property="og:title"]');
            $ogDescription = $page->filter('head meta[property="og:description"]');
            $this->assertCount(1, $ogTitle);
            $this->assertCount(1, $ogDescription);
            $this->assertSame($title.' — Общество ревнителей санскрита', $ogTitle->attr('content'));
            $this->assertSame($title, $ogDescription->attr('content'));
            $this->assertSame($title, $page->filter('head meta[name="description"]')->attr('content'));
            $this->assertSame($title, $page->filter('main h1')->text());
        }
    }
}
