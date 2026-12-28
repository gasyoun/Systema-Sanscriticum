<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseDesignAsset;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicLinkPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_sees_complete_cards_in_the_initial_html_without_tracking_parameters(): void
    {
        config(['partner.enabled' => true]);
        Http::preventStrayRequests();
        foreach (['/online/materialy', '/online', '/s', '/slovar', '/prepodavately', '/poisk', '/login', '/partners'] as $path) {
            $url = 'https://samskrte.ru'.$path;
            $page = new Crawler($this->get($url.'?utm_source=fixture')->assertOk()->getContent());
            $tags = [];
            foreach (['og:url', 'og:title', 'og:description', 'og:image', 'og:type', 'og:site_name', 'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image'] as $key) {
                $attr = str_starts_with($key, 'og:') ? 'property' : 'name';
                $tag = $page->filter("head meta[$attr=\"$key\"]");
                $this->assertCount(1, $tag, "$path $key");
                $tags[$key] = $tag->attr('content');
                $this->assertNotEmpty($tags[$key], "$path $key");
            }
            $this->assertSame($url, $tags['og:url']);
            $this->assertSame('summary_large_image', $tags['twitter:card']);
            foreach (['title', 'image', 'description'] as $key) {
                $this->assertSame($tags['og:'.$key], $tags['twitter:'.$key]);
            }
            $this->assertStringStartsWith('https://samskrte.ru/images/', $tags['og:image']);
            $size = getimagesize(public_path(parse_url($tags['og:image'], PHP_URL_PATH)));
            $this->assertGreaterThanOrEqual(1200, $size[0]);
            $this->assertSame((string) $size[0], $page->filter('head meta[property="og:image:width"]')->attr('content'));
            if ($path === '/online/materialy') {
                $this->assertStringContainsString('Материалы', $tags['og:title']);
                $this->assertStringContainsString('бесплатно', $tags['og:description']);
                $this->assertStringEndsWith('/og-materials.jpg', $tags['og:image']);
            }
        }
    }

    public function test_course_shares_its_own_artwork_and_falls_back_when_the_upload_is_missing(): void
    {
        $disk = Storage::fake('public');
        $course = Course::factory()->create(['title' => 'Письмо & «Чтение»', 'slug' => 'synthetic-writing']);
        $path = 'course-design/example.jpg';
        CourseDesignAsset::create(['course_id' => $course->id, 'format' => '4:3', 'disk' => 'public', 'path' => $path]);
        $url = 'https://samskrte.ru/k/'.$course->slug;
        $this->get($url)->assertOk()->assertSee('property="og:image" content="https://samskrte.ru/images/og-main-preview.jpg"', false);

        $disk->put($path, file_get_contents(public_path('images/og-materials.jpg')));
        $page = new Crawler($this->get($url)->assertOk()->getContent());
        $this->assertSame('https://samskrte.ru/storage/'.$path, $page->filter('head meta[property="og:image"]')->attr('content'));
        $this->assertSame($course->title, $page->filter('head meta[property="og:title"]')->attr('content'));
    }

    public function test_personal_links_do_not_get_public_cards(): void
    {
        Route::middleware('web')->get('/synthetic-personal/{token}', fn () => view('layouts.shop'));
        $this->get('/synthetic-personal/0')->assertOk()->assertDontSee('property="og:url"', false)->assertDontSee('twitter:card');
    }

    public function test_open_lesson_can_cache_its_own_rutube_mirror_when_youtube_is_unreachable(): void
    {
        $disk = Storage::fake('public');
        $mirror = '0123456789abcdef0123456789abcdef';
        $image = 'https://pic.rtbcdn.ru/video/2026-04-16/f2/cb/'.$mirror.'.jpg';
        $bytes = file_get_contents(public_path('images/og-main-preview.jpg'));
        Http::preventStrayRequests();
        Http::fake([
            'img.youtube.com/*' => Http::failedConnection(),
            "https://rutube.ru/api/video/$mirror/thumbnail/" => Http::sequence()
                ->push(['url' => 'https://pic.rtbcdn.ru.example.org/video/poster.jpg'])
                ->push(['url' => $image]),
            $image => Http::response($bytes, 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $lesson = Lesson::factory()->for(Course::factory())->create([
            'is_free' => true, 'is_published' => false, 'show_on_main' => true,
            'youtube_url' => 'https://youtu.be/abc12345678', 'rutube_url' => "https://rutube.ru/video/$mirror/",
        ]);
        $url = '/video-thumb/abc12345678.jpg';
        $this->get($url)->assertNotFound();
        $lesson->update(['is_published' => true]);
        $this->get($url)->assertNotFound();
        $disk->assertMissing('video-thumbs/abc12345678.jpg');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame($bytes, $disk->get('video-thumbs/abc12345678.jpg'));
        $this->get($url)->assertOk();
        Http::assertSentCount(6);
    }
}
