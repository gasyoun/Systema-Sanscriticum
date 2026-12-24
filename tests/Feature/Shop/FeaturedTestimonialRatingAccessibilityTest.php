<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class FeaturedTestimonialRatingAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_featured_review_ratings_have_one_accessible_label_and_no_fabricated_ratings(): void
    {
        Http::preventStrayRequests();
        $mediaUrl = 'https://fixture.invalid/review';
        $fixtures = [
            ['Учебный отзыв о раздатке', null, null],
            ['Учебный отзыв о темпе', 1, null],
            ['Учебный отзыв о практике', 4, $mediaUrl],
            ['Учебный отзыв об упражнениях', 5, null],
        ];

        foreach ($fixtures as [$body, $rating, $media]) {
            Testimonial::create([
                'author_name' => 'Учебный автор',
                'body' => $body,
                'rating' => $rating,
                'media_url' => $media,
                'is_visible' => true,
                'is_featured' => true,
            ]);
        }

        $response = $this->get('/online')->assertOk();
        $this->assertGuest();
        $page = new Crawler($response->getContent());
        $cards = $page->filter('[data-analytics="featured-testimonials"] figure');
        $this->assertCount(count($fixtures), $cards);

        foreach (array_reverse($fixtures) as $index => [$body, $rating]) {
            $card = $cards->eq($index);
            $this->assertSame($body, $card->filter('blockquote')->text());
            $graphic = $card->filter('[role="img"][aria-label]');
            if ($rating === null) {
                $this->assertCount(0, $graphic);
                $this->assertCount(0, $card->filter('i.fa-star'));

                continue;
            }

            $this->assertCount(1, $graphic, 'A visible star rating must expose one named graphic.');
            $this->assertSame("Оценка: {$rating} из 5", $graphic->attr('aria-label'));
            $this->assertCount(5, $graphic->filter('i.fa-star[aria-hidden="true"]'));
            $this->assertCount($rating, $graphic->filter('i.fas.fa-star'));
        }

        $media = $cards->selectLink('Смотреть/слушать отзыв');
        $this->assertCount(1, $media);
        $this->assertSame($mediaUrl, $media->attr('href'));
        $this->assertSame('_blank', $media->attr('target'));
    }
}
