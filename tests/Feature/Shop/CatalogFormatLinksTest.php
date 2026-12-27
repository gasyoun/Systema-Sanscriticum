<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Category;
use App\Models\Course;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CatalogFormatLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_format_links_keep_topic_and_level_including_editorial_links(): void
    {
        Http::preventStrayRequests();
        $topic = Category::factory()->create(['slug' => 'fixture-format-links', 'is_visible' => true]);
        $course = Course::factory()->live()->create(['title' => 'Synthetic Grammar Course', 'level' => 'beginner']);
        $course->categories()->attach($topic);
        Course::factory()->create(['format' => 'recorded', 'level' => 'beginner'])->categories()->attach($topic);
        Course::factory()->live()->create(['title' => 'Synthetic Other Course', 'level' => 'beginner']);
        $prefix = '/online/kategoriya/fixture-format-links';
        $suffix = '/uroven/beginner';
        $page = new Crawler($this->get($prefix.'/format/recorded'.$suffix)->assertOk()->getContent());

        foreach (['', 'live', 'enrolling', 'recorded'] as $format) {
            $path = $prefix.($format === '' ? '' : '/format/'.$format).$suffix;
            $links = $this->formatLinks($page, $format);
            $this->assertGreaterThanOrEqual(in_array($format, ['live', 'recorded'], true) ? 2 : 1, $links->count());
            foreach ($links as $link) {
                $this->assertSame(url($path), $link->getAttribute('href'));
            }
        }

        $this->get($this->formatLinks($page, 'live')->first()->attr('href'))
            ->assertOk()->assertSeeText($course->title)->assertDontSeeText('Synthetic Other Course');
    }

    public function test_format_links_keep_teacher_and_multiword_search(): void
    {
        Http::preventStrayRequests();
        $topic = Category::factory()->create(['slug' => 'fixture-format-search', 'is_visible' => true]);
        $teacher = Teacher::factory()->create(['name' => 'Тестовый Преподаватель']);
        $course = Course::factory()->live()->create([
            'title' => 'Synthetic Grammar Links', 'teacher_id' => $teacher->id, 'level' => 'beginner',
        ]);
        $course->categories()->attach($topic);
        Course::factory()->live()->create([
            'title' => 'Other Grammar Links', 'teacher_id' => $teacher->id, 'level' => 'beginner',
        ]);
        $prefix = '/online/kategoriya/fixture-format-search';
        $suffix = '/uroven/beginner/prepodavatel/'.rawurlencode('Тестовый-Преподаватель').'/poisk/Grammar-Links';
        $page = new Crawler($this->get($prefix.'/format/recorded'.$suffix)->assertOk()->getContent());
        $link = $this->formatLinks($page, 'live')->first();
        $this->assertSame(url($prefix.'/format/live'.$suffix), $link->attr('href'));
        $this->get($link->attr('href'))->assertOk()
            ->assertSeeText($course->title)->assertDontSeeText('Other Grammar Links');
    }

    private function formatLinks(Crawler $page, string $format): Crawler
    {
        return $page->filter('a')->reduce(
            fn (Crawler $link): bool => $link->attr('wire:click.prevent') === "\$set('format', '{$format}')",
        );
    }
}
