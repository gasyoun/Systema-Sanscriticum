<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class HomeArchivedCourseCoversTest extends TestCase
{
    use RefreshDatabase;

    public function test_collapsed_course_list_keeps_cover_urls_but_defers_loading(): void
    {
        $this->withoutVite();
        LandingPage::create([
            'slug' => 'archived-course-with-cover',
            'title' => 'Archived course',
            'image_path' => 'covers/archived-course.jpg',
            'is_active' => true,
            'is_listed' => true,
        ]);

        $response = $this->get('/')->assertOk();
        $section = (new Crawler($response->getContent()))->filter('details#all-courses');
        $this->assertCount(1, $section);
        $this->assertNull($section->attr('open'));
        $this->assertCount(1, $section->filter('summary'));

        $cover = $section->filter('a[href="'.url('/archived-course-with-cover').'"] img');
        $this->assertCount(1, $cover);
        $this->assertSame(asset('storage/covers/archived-course.jpg'), $cover->attr('src'));
        $this->assertSame('Archived course', $cover->attr('alt'));
        $this->assertSame('lazy', $cover->attr('loading'));
        $this->assertSame('async', $cover->attr('decoding'));
    }
}
