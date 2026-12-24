<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Category;
use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CatalogFormatCategoryCountTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('catalogPaths')]
    public function test_topic_counts_follow_format_and_keep_alternative_topics(
        string $path,
        int $philosophyCount,
        int $grammarCount,
        bool $empty,
    ): void {
        $philosophy = Category::factory()->create([
            'slug' => 'catalog-format-philosophy',
            'name' => 'Тестовая философия',
            'is_visible' => true,
        ]);
        $grammar = Category::factory()->create([
            'slug' => 'catalog-format-grammar',
            'name' => 'Тестовая грамматика',
            'is_visible' => true,
        ]);
        Course::factory()->live()->create()->categories()->attach($philosophy);
        Course::factory()->live()->create()->categories()->attach($grammar);
        Course::factory()->create(['format' => 'recorded'])->categories()->attach($grammar);

        $page = new Crawler($this->get($path)->assertOk()->getContent());

        $this->assertTopicCount($page, $philosophy, $philosophyCount);
        $this->assertTopicCount($page, $grammar, $grammarCount);
        $this->assertCount($empty ? 1 : 0, $page->filterXPath('//h3[normalize-space(.) = "Ничего не найдено"]'));
    }

    public static function catalogPaths(): array
    {
        return [
            'all public formats' => ['/online', 1, 2, false],
            'only recordings' => ['/online/format/recorded', 0, 1, false],
            'only live courses' => ['/online/format/live', 1, 1, false],
            'empty recording topic keeps other topics' => ['/online/kategoriya/catalog-format-philosophy/format/recorded', 0, 1, true],
            'selected live topic keeps other topics' => ['/online/kategoriya/catalog-format-philosophy/format/live', 1, 1, false],
        ];
    }

    public function test_recorded_format_with_only_uncategorized_courses_uses_existing_editorial_fallback(): void
    {
        $philosophy = Category::factory()->create(['is_visible' => true]);
        Course::factory()->live()->create()->categories()->attach($philosophy);
        $recorded = Course::factory()->create([
            'format' => 'recorded',
            'title' => 'Синтетическая запись без темы',
        ]);

        $response = $this->get('/online/format/recorded')->assertOk()->assertSeeText($recorded->title);
        $page = new Crawler($response->getContent());
        $editorial = $page->filter('[data-analytics="editorial-entrances"]');
        $this->assertCount(1, $editorial);
        $this->assertStringNotContainsString('Тема с наибольшим выбором', $editorial->text());

        $fallback = $editorial->filter('a')->reduce(fn (Crawler $link) => str_contains($link->text(), 'Весь каталог'));
        $this->assertCount(1, $fallback);
        $this->assertSame(route('shop.index'), $fallback->attr('href'));
        $this->assertCount(0, $this->topicChip($page, $philosophy));
    }

    public function test_unfiltered_catalog_keeps_topics_when_courses_have_no_category(): void
    {
        $category = Category::factory()->create(['is_visible' => true]);
        Course::factory()->create(['format' => 'recorded']);

        $page = new Crawler($this->get('/online')->assertOk()->getContent());

        $this->assertTopicCount($page, $category, 0);
    }

    private function assertTopicCount(Crawler $page, Category $category, int $count): void
    {
        $chip = $this->topicChip($page, $category);
        $this->assertCount(1, $chip);
        $this->assertSame((string) $count, $chip->filter('span')->last()->text());
    }

    private function topicChip(Crawler $page, Category $category): Crawler
    {
        return $page->filterXPath('//a[@*[name() = "wire:key" and . = "cat-'.$category->getKey().'"]]');
    }
}
