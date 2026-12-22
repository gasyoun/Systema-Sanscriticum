<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PromoReviewScreenshotKeyboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_screenshots_have_named_native_openers_and_close_control(): void
    {
        Http::preventStrayRequests();
        Storage::fake('public');
        LandingPage::create([
            'title' => 'Учебные отзывы',
            'slug' => 'review-screenshot-keyboard-fixture',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'reviews_block',
                'data' => ['reviews' => [
                    ['name' => 'Учебный автор А', 'images' => ['fixture/a.jpg', 'fixture/b.jpg']],
                    ['name' => 'Учебный автор Б', 'images' => ['fixture/c.jpg']],
                ]],
            ]],
        ]);
        $response = $this->get(route('promo.show', 'review-screenshot-keyboard-fixture'))->assertOk();
        $page = new Crawler($response->getContent());
        $openers = $page->filter('button[aria-label^="Увеличить скриншот отзыва"]');
        $this->assertCount(3, $openers);
        $this->assertCount(3, array_unique($openers->each(fn ($button) => $button->attr('aria-label'))));
        foreach ($openers as $element) {
            $button = new Crawler($element);
            $this->assertSame('button', $button->attr('type'));
            $this->assertStringContainsString('openLightbox(', $element->getAttribute('x-on:click'));
            $this->assertSame('', $button->filter('img')->attr('alt'));
        }
        $this->assertCount(1, $page->filter('button[aria-label="Закрыть скриншот"][type="button"]'));
        $this->assertCount(1, $page->filter('[role="dialog"][aria-label="Скриншот отзыва"]'));
    }
}
