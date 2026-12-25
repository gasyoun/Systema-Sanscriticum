<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Article;
use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class MaterialsFilterProgressiveEnhancementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_response_cloaks_only_the_script_dependent_filters(): void
    {
        $article = Article::create([
            'slug' => 'filter-fallback-article',
            'title' => 'Синтетическая статья',
            'body' => '<p>Тестовая статья.</p>',
            'is_published' => true,
            'published_at' => '2025-01-01 10:00:00',
        ]);
        $course = Course::factory()->create(['slug' => 'filter-fallback-course', 'is_visible' => true]);
        Lesson::factory()->for($course)->create([
            'title' => 'Синтетический открытый урок',
            'is_preview' => true,
            'is_published' => true,
            'lesson_date' => '2025-01-02 10:00:00',
        ]);

        $response = $this->get(route('shop.materials'))->assertOk();
        $page = new Crawler($response->getContent());

        $this->assertCount(1, $page->filter('[data-analytics="materials-filter"][x-cloak]'));
        $this->assertCount(3, $page->filter('[data-analytics="materials-filter"] button'));
        $this->assertCount(1, $page->filter('[data-analytics="materials-filter"] button[aria-pressed="true"]'));
        $cardLinks = $page->filterXPath('//*[@data-analytics="materials-card" and not(ancestor-or-self::*[@x-cloak])]//a[h2]');
        $this->assertSame(
            [route('shop.course.preview', $course->slug), route('articles.show', $article->slug)],
            $cardLinks->each(fn (Crawler $link): ?string => $link->attr('href')),
        );
    }
}
