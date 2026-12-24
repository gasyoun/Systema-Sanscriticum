<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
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

    public function test_review_numeric_screenshots_are_batched_and_keep_original_openers(): void
    {
        Http::preventStrayRequests();
        Storage::fake('public');
        $ids = [];
        foreach (['a', 'b'] as $name) {
            $path = 'media/fixture-review-'.$name.'.svg';
            Storage::disk('public')->put($path, 'synthetic image fixture', 'public');
            $ids[] = DB::table('media')->insertGetId([
                'disk' => 'public',
                'directory' => 'media',
                'visibility' => 'public',
                'name' => 'fixture-review-'.$name,
                'path' => $path,
                'ext' => 'svg',
            ]);
        }
        [$id, $other] = $ids;
        $reviews = [
            [
                'name' => 'Учебный автор А',
                'images' => [$id, str_pad((string) $id, 4, '0', STR_PAD_LEFT), $id.'e0', $id.'.0', $other, $id + 0.5, 999999, 0, 'fixture/legacy-a.jpg'],
            ],
            [
                'name' => 'Учебный автор Б',
                'images' => [$id, $other, 'fixture/legacy-b.jpg'],
            ],
        ];
        LandingPage::create([
            'title' => 'Учебные отзывы',
            'slug' => 'review-screenshot-media-batch',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'reviews_block',
                'data' => ['reviews' => $reviews],
            ]],
        ]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('promo.show', 'review-screenshot-media-batch'))->assertOk();
            $mediaQueries = collect(DB::getQueryLog())->filter(
                fn ($entry): bool => preg_match('/\bfrom\s+media\b/i', str_replace(['"', chr(96)], '', $entry['query'])) === 1,
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $mediaQueries);

        $urlA = Storage::disk('public')->url('media/fixture-review-a.svg');
        $urlB = Storage::disk('public')->url('media/fixture-review-b.svg');
        $expected = [
            'Увеличить скриншот отзыва Учебный автор А (1.1)' => $urlA,
            'Увеличить скриншот отзыва Учебный автор А (1.2)' => $urlA,
            'Увеличить скриншот отзыва Учебный автор А (1.3)' => $urlA,
            'Увеличить скриншот отзыва Учебный автор А (1.4)' => $urlA,
            'Увеличить скриншот отзыва Учебный автор А (1.5)' => $urlB,
            'Увеличить скриншот отзыва Учебный автор А (1.9)' => Storage::url('fixture/legacy-a.jpg'),
            'Увеличить скриншот отзыва Учебный автор Б (2.1)' => $urlA,
            'Увеличить скриншот отзыва Учебный автор Б (2.2)' => $urlB,
            'Увеличить скриншот отзыва Учебный автор Б (2.3)' => Storage::url('fixture/legacy-b.jpg'),
        ];
        $page = new Crawler($response->getContent());
        $openers = $page->filter('button[aria-label^="Увеличить скриншот отзыва"]');
        $this->assertCount(count($expected), $openers);
        $actual = [];
        foreach ($openers as $element) {
            $button = new Crawler($element);
            $url = $button->filter('img')->attr('src');
            $actual[$button->attr('aria-label')] = $url;
            $this->assertSame('button', $button->attr('type'));
            $this->assertSame('', $button->filter('img')->attr('alt'));
            $this->assertSame('openLightbox('.Js::from($url)->toHtml().', $el)', $element->getAttribute('x-on:click'));
        }
        $this->assertSame($expected, $actual);
    }
}
