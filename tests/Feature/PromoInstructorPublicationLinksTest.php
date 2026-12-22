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

    public function test_instructor_photo_and_publication_covers_batch_numeric_media_without_changing_cards(): void
    {
        Http::preventStrayRequests();
        Storage::fake('public');
        $ids = [];
        foreach (['photo', 'cover'] as $name) {
            $path = 'media/fixture-instructor-'.$name.'.svg';
            Storage::disk('public')->put($path, 'synthetic image fixture', 'public');
            $ids[] = DB::table('media')->insertGetId([
                'disk' => 'public',
                'directory' => 'media',
                'visibility' => 'public',
                'name' => 'fixture-instructor-'.$name,
                'path' => $path,
                'ext' => 'svg',
            ]);
        }
        [$photo, $cover] = $ids;
        $images = [
            $cover, str_pad((string) $cover, 4, '0', STR_PAD_LEFT),
            $cover.'e0', $cover.'.0', $photo, $cover + 0.5,
            999999, null, 'legacy.svg', '',
        ];
        $publications = array_map(fn ($image, $index) => [
            'title' => 'Синтетическое издание '.$index,
            'image' => $image,
            'type' => $index % 2 === 0 ? 'Книга' : 'Статья',
            'url' => $index % 2 === 0 ? 'https://example.test/book?a=1&b=2' : 'urn:isbn:123',
        ], $images, array_keys($images));

        $landing = LandingPage::create([
            'title' => 'Учебная страница преподавателя',
            'slug' => 'instructor-publication-image-batch',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'instructor_block',
                'data' => [
                    'name' => 'Синтетический преподаватель',
                    'role' => 'Преподаватель',
                    'image' => $photo,
                    'publications' => $publications,
                ],
            ]],
        ]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('promo.show', $landing->slug))->assertOk();
            $mediaQueries = collect(DB::getQueryLog())->filter(
                fn ($entry): bool => preg_match('/\bfrom\s+media\b/i', str_replace(['"', chr(96)], '', $entry['query'])) === 1,
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(2, $mediaQueries); // one batched numeric query, one unchanged legacy find

        $page = new Crawler($response->getContent());
        $photoUrl = Storage::disk('public')->url('media/fixture-instructor-photo.svg');
        $coverUrl = Storage::disk('public')->url('media/fixture-instructor-cover.svg');
        $photoImage = $page->filterXPath('//img[@alt="Синтетический преподаватель"]');
        $this->assertCount(1, $photoImage);
        $this->assertSame($photoUrl, $photoImage->attr('src'));

        $expected = [$coverUrl, $coverUrl, $coverUrl, $coverUrl, $photoUrl, null, null, null, null, null];
        foreach ($publications as $index => $publication) {
            $heading = $page->filterXPath('//h4[normalize-space(.)="'.$publication['title'].'"]');
            $this->assertCount(1, $heading);
            $wrapper = $heading->ancestors()->reduce(fn (Crawler $node) => in_array('items-start', explode(' ', $node->attr('class') ?? ''), true))->first();
            if ($index % 2 === 0) {
                $this->assertSame('a', $wrapper->nodeName());
                $this->assertSame($publication['url'], $wrapper->attr('href'));
                $this->assertSame('_blank', $wrapper->attr('target'));
                $this->assertSame('noopener noreferrer', $wrapper->attr('rel'));
            } else {
                $this->assertSame('div', $wrapper->nodeName());
                $this->assertNull($wrapper->attr('href'));
            }
            $image = $wrapper->filter('img');
            $this->assertCount($expected[$index] === null ? 0 : 1, $image);
            $this->assertCount($expected[$index] === null ? 1 : 0, $wrapper->filter('.fa-book'));
            if ($expected[$index] !== null) {
                $this->assertSame($expected[$index], $image->attr('src'));
                $this->assertSame($publication['title'], $image->attr('alt'));
            }
        }
    }
}
