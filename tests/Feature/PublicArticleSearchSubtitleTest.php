<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ArticleCategory;
use App\Support\SearchIndexBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicArticleSearchSubtitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_categorized_article_is_found_by_subtitle_title_and_category(): void
    {
        $category = ArticleCategory::create(['name' => 'Учебная филология', 'slug' => 'search-fixture-category']);
        $this->article('search-fixture-categorized', 'Синтетическое пособие:', 'редкий оборот в предложении', $category);
        $item = [
            'type' => 'статья',
            'title' => 'Синтетическое пособие: редкий оборот в предложении',
            'url' => '/s/search-fixture-categorized',
            'hint' => 'Учебная филология',
        ];

        foreach (['редкий оборот', 'Синтетическое пособие', 'Учебная филология'] as $query) {
            $this->get('/poisk/'.rawurlencode($query))
                ->assertOk()
                ->assertViewHas('articles', fn ($articles) => $articles->all() === [$item])
                ->assertSee($item['title'])
                ->assertSee($item['hint']);
        }

        $this->assertSame($item, collect(app(SearchIndexBuilder::class)->build())->firstWhere('url', $item['url']));
    }

    public function test_existing_title_and_subtitle_hints_do_not_get_repeated(): void
    {
        $category = ArticleCategory::create(['name' => 'Редкий оборот', 'slug' => 'search-fixture-term']);
        $this->article('search-fixture-no-category', 'Пособие без рубрики', 'Порядок слов');
        $this->article('search-fixture-in-title', 'Пособие: редкий оборот в предложении', 'редкий оборот в предложении', $category);
        $this->article('search-fixture-in-hint', 'Заметки к пособию', 'редкий оборот', $category);
        $this->article('search-fixture-no-subtitle', 'Пособие без подзаголовка', null, $category);

        $items = collect(app(SearchIndexBuilder::class)->build())->keyBy('url');

        $this->assertSame('Пособие без рубрики', $items['/s/search-fixture-no-category']['title']);
        $this->assertSame('Порядок слов', $items['/s/search-fixture-no-category']['hint']);
        $this->assertSame('Пособие: редкий оборот в предложении', $items['/s/search-fixture-in-title']['title']);
        $this->assertSame('Заметки к пособию', $items['/s/search-fixture-in-hint']['title']);
        $this->assertSame('Редкий оборот', $items['/s/search-fixture-in-hint']['hint']);
        $this->assertSame('Пособие без подзаголовка', $items['/s/search-fixture-no-subtitle']['title']);
    }

    private function article(string $slug, string $title, ?string $subtitle, ?ArticleCategory $category = null): void
    {
        Article::create([
            'slug' => $slug,
            'title' => $title,
            'subtitle' => $subtitle,
            'category_id' => $category?->id,
            'body' => 'Синтетическая опубликованная статья.',
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);
    }
}
