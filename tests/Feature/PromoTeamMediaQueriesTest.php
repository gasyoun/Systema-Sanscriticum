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

final class PromoTeamMediaQueriesTest extends TestCase
{
    use RefreshDatabase;

    private function page(string $slug, array $items): LandingPage
    {
        return LandingPage::create([
            'title' => 'Учебная команда',
            'slug' => $slug,
            'is_active' => true,
            'is_listed' => false,
            'content' => [['type' => 'team_block', 'data' => ['items' => $items]]],
        ]);
    }

    private function mediaQueryCount(): int
    {
        return collect(DB::getQueryLog())->filter(fn ($entry) => preg_match('/\bfrom\s+media\b/i', str_replace(['"', chr(96)], '', $entry['query'])))->count();
    }

    public function test_team_photos_are_loaded_once_and_missing_images_use_placeholders(): void
    {
        Http::preventStrayRequests();
        Storage::fake('public');
        Storage::disk('public')->put('media/fixture.jpg', 'synthetic image fixture', 'public');
        $mediaId = DB::table('media')->insertGetId([
            'disk' => 'public', 'directory' => 'media', 'visibility' => 'public',
            'name' => 'fixture', 'path' => 'media/fixture.jpg', 'ext' => 'jpg',
        ]);
        $page = $this->page('team-media-fixture', [
            ['name' => 'Учебный А', 'image' => $mediaId],
            ['name' => 'Учебный Б', 'image' => str_pad((string) $mediaId, 4, '0', STR_PAD_LEFT)],
            ['name' => 'Учебный В', 'image' => 99999],
            ['name' => 'Учебный Г'],
            ['name' => 'Учебный Д', 'image' => null],
        ]);

        DB::enableQueryLog();
        $response = $this->get(route('promo.show', $page->slug))->assertOk();
        $this->assertSame(1, $this->mediaQueryCount());
        DB::disableQueryLog();
        $section = (new Crawler($response->getContent()))->filter('#team');
        $this->assertCount(5, $section->filter('h3'));
        $this->assertSame(['Учебный А', 'Учебный Б'], $section->filter('img')->each(fn (Crawler $img) => $img->attr('alt')));
        $this->assertSame([Storage::disk('public')->url('media/fixture.jpg'), Storage::disk('public')->url('media/fixture.jpg')], $section->filter('img')->each(fn (Crawler $img) => $img->attr('src')));
        $this->assertCount(3, $section->filter('.fa-user'));
    }

    public function test_team_without_images_never_queries_media(): void
    {
        Http::preventStrayRequests();
        $page = $this->page('team-no-media-fixture', [['name' => 'Учебный А'], ['name' => 'Учебный Б', 'image' => null]]);
        DB::enableQueryLog();
        $response = $this->get(route('promo.show', $page->slug))->assertOk();
        $this->assertSame(0, $this->mediaQueryCount());
        DB::disableQueryLog();
        $this->assertCount(2, (new Crawler($response->getContent()))->filter('#team .fa-user'));
    }
}
