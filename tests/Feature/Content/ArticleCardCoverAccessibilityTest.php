<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class ArticleCardCoverAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_cover_is_decorative_with_or_without_an_image(): void
    {
        Http::preventStrayRequests();
        Storage::fake();

        $fixtures = [
            ['slug' => 'card-with-cover', 'title' => 'Статья с обложкой', 'cover_path' => 'articles/fixture.jpg'],
            ['slug' => 'card-without-cover', 'title' => 'Статья без обложки', 'cover_path' => null],
        ];
        foreach ($fixtures as $fixture) {
            Article::create(array_merge([
                'excerpt' => 'Короткий анонс.',
                'body' => '<p>Тестовая статья.</p>',
                'reading_time' => 5,
                'is_published' => true,
                'published_at' => now()->subDay(),
            ], $fixture));
        }

        $response = $this->get('/s')->assertOk();
        $page = new Crawler($response->getContent());

        foreach ($fixtures as $fixture) {
            $url = route('articles.show', $fixture['slug']);
            $card = $page->filter('a.article-card')->reduce(fn (Crawler $link): bool => $link->attr('href') === $url);
            $this->assertCount(1, $card);

            $body = $card->filter('.article-card__body');
            $this->assertCount(1, $body);
            $this->assertNotSame('true', $body->attr('aria-hidden'));
            $this->assertSame($fixture['title'], $body->filter('h3.article-card__title')->text());

            $cover = $card->filter('.article-card__cover[aria-hidden="true"]');
            $this->assertCount(1, $cover);
            if ($fixture['cover_path'] !== null) {
                $this->assertCount(1, $cover->filter('img[alt=""]'));
            } else {
                $this->assertCount(0, $cover->filter('img'));
                $this->assertStringContainsString('संस्कृत', $cover->text());
            }
        }
    }
}
