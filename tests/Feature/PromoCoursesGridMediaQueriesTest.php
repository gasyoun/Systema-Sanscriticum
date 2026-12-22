<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PromoCoursesGridMediaQueriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('public');
        config()->set('media.webp.enabled', false);
        config()->set('media.responsive.enabled', false);
        config()->set('curator.visibility', 'public');
        config()->set('curator.should_check_exists', true);
    }

    private function grid(): LandingPage
    {
        return LandingPage::create([
            'title' => 'Synthetic grid',
            'slug' => 'audit-grid-media-index',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'courses_grid',
                'data' => ['title' => 'Synthetic courses', 'limit' => 2],
            ]],
        ]);
    }

    private function media(string $name): int
    {
        $path = 'media/'.$name.'.png';
        Storage::disk('public')->put($path, 'synthetic image bytes', ['visibility' => 'public']);

        return (int) DB::table('media')->insertGetId([
            'disk' => 'public',
            'directory' => 'media',
            'visibility' => 'public',
            'name' => $name,
            'path' => $path,
            'ext' => 'png',
            'type' => 'image',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function listed(string $slug, ?string $image, int $order, array $content = []): void
    {
        $landing = LandingPage::create([
            'title' => $slug,
            'slug' => $slug,
            'is_active' => true,
            'is_listed' => true,
            'image_path' => $image,
            'content' => $content,
        ]);

        DB::table('landing_pages')->where('id', $landing->id)->update([
            'created_at' => now()->subMinutes($order),
        ]);
    }

    /** @return array{Crawler, int} */
    private function getGrid(LandingPage $grid): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('promo.show', $grid->slug))->assertOk()->assertViewIs('promo.show');
            $mediaQueries = collect(DB::getQueryLog())->filter(
                fn (array $query): bool => preg_match('/\\bfrom\\s+[`"]?media[`"]?\\b/i', $query['query']) === 1,
            )->count();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return [(new Crawler($response->getContent()))->filterXPath('//div[starts-with(@x-show,"Math.ceil")]'), $mediaQueries];
    }

    public function test_curator_covers_load_once_and_keep_card_destinations_and_fallbacks(): void
    {
        $grid = $this->grid();
        $mediaA = $this->media('synthetic-grid-a');
        $mediaB = $this->media('synthetic-grid-b');
        $legacy = 'media/synthetic-grid-legacy.png';
        Storage::disk('public')->put($legacy, 'synthetic image bytes', ['visibility' => 'public']);

        $this->listed('grid-cover-a', (string) $mediaA, 1);
        $this->listed('grid-cover-duplicate', '0'.$mediaA, 2);
        $this->listed('grid-cover-content', null, 3, [['data' => ['cover' => $mediaB]]]);
        $this->listed('grid-cover-static', $legacy, 4);
        $this->listed('grid-cover-deleted', (string) ($mediaB + 100000), 5);
        $this->listed('grid-cover-none', null, 6);
        LandingPage::create(['title' => 'Excluded', 'slug' => 'grid-cover-unlisted', 'is_active' => true, 'is_listed' => false]);

        [$cards, $mediaQueries] = $this->getGrid($grid);

        $this->assertSame(1, $mediaQueries);
        $this->assertCount(6, $cards);
        $actual = $cards->each(function (Crawler $card): array {
            $image = $card->filter('img');

            return [
                $card->filter('a')->attr('href'),
                $image->count() ? $image->attr('src') : null,
            ];
        });
        $this->assertSame([
            [url('/grid-cover-a'), Storage::disk('public')->url('media/synthetic-grid-a.png')],
            [url('/grid-cover-duplicate'), Storage::disk('public')->url('media/synthetic-grid-a.png')],
            [url('/grid-cover-content'), Storage::disk('public')->url('media/synthetic-grid-b.png')],
            [url('/grid-cover-static'), asset('storage/'.$legacy)],
            [url('/grid-cover-deleted'), null],
            [url('/grid-cover-none'), null],
        ], $actual);
    }

    public function test_no_curator_ids_means_no_media_lookup(): void
    {
        $grid = $this->grid();
        $this->listed('grid-only-legacy', 'media/legacy-cover.png', 1);
        $this->listed('grid-no-cover', null, 2);

        [$cards, $mediaQueries] = $this->getGrid($grid);

        $this->assertCount(2, $cards);
        $this->assertSame(0, $mediaQueries);
        $this->assertSame(asset('storage/media/legacy-cover.png'), $cards->eq(0)->filter('img')->attr('src'));
        $this->assertCount(0, $cards->eq(1)->filter('img'));
    }
}
