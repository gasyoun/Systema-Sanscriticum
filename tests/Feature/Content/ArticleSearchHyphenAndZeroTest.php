<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\Article;
use App\Models\ArticleCategory;
use App\Support\ArticlesCatalogUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ArticleSearchHyphenAndZeroTest extends TestCase
{
    use RefreshDatabase;

    private function makeArticle(array $attrs = []): Article
    {
        return Article::create(array_merge([
            'slug' => 'article-'.Str::lower(Str::random(8)),
            'title' => 'Контрольная статья',
            'excerpt' => 'Короткий анонс.',
            'body' => '<p>Тело статьи.</p>',
            'reading_time' => 5,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ], $attrs));
    }

    private function encodedPath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    public function test_hyphenated_search_url_finds_title_subtitle_and_excerpt_matches(): void
    {
        $this->makeArticle(['title' => 'Учебный-курс Дельта']);
        $this->makeArticle([
            'title' => 'Обычный заголовок',
            'subtitle' => 'Подзаголовок-раздел Эпсилон',
        ]);
        $this->makeArticle([
            'title' => 'Третий заголовок',
            'excerpt' => 'Анонс-раздел Дзета',
        ]);
        $this->makeArticle(['title' => 'УчебныйКурсДельта']);

        $this->get($this->encodedPath(ArticlesCatalogUrl::build(null, 'Учебный-курс Дельта')))
            ->assertOk()
            ->assertSee('Учебный-курс Дельта')
            ->assertDontSee('УчебныйКурсДельта');

        $this->get($this->encodedPath(ArticlesCatalogUrl::build(null, 'Подзаголовок-раздел Эпсилон')))
            ->assertOk()
            ->assertSee('Обычный заголовок');

        $this->get($this->encodedPath(ArticlesCatalogUrl::build(null, 'Анонс-раздел Дзета')))
            ->assertOk()
            ->assertSee('Третий заголовок');
    }

    public function test_legacy_space_encoded_url_still_finds_spaced_title(): void
    {
        $this->makeArticle(['title' => 'Учебный курс Гамма']);

        $this->get($this->encodedPath(ArticlesCatalogUrl::build(null, 'Учебный курс Гамма')))
            ->assertOk()
            ->assertSee('Учебный курс Гамма');
    }

    public function test_zero_search_keeps_category_and_pagination_after_redirect(): void
    {
        $category = ArticleCategory::create(['name' => 'Йога', 'slug' => 'yoga']);
        for ($i = 1; $i <= 10; $i++) {
            $this->makeArticle([
                'category_id' => $category->id,
                'title' => 'Тема 0, часть '.$i,
                'published_at' => now()->subMinutes($i),
            ]);
        }
        $this->makeArticle(['category_id' => $category->id, 'title' => 'Без цифр']);
        $this->makeArticle(['title' => 'Не из рубрики 0']);

        $this->get('/s?category=yoga&q=0&page=2')
            ->assertRedirect('/s/rubrika/yoga/poisk/0?page=2');

        $this->get('/s/rubrika/yoga/poisk/0?page=2')
            ->assertOk()
            ->assertSee('Тема 0, часть 10')
            ->assertDontSee('Без цифр')
            ->assertDontSee('Не из рубрики 0')
            ->assertSee('href="'.url('/s/rubrika/yoga/poisk/0').'?page=1"', false);
    }

    public function test_hyphen_only_search_url_preserves_literal_hyphens(): void
    {
        $this->makeArticle(['title' => 'Дефисный-Маркер']);
        $this->makeArticle(['title' => 'Раздельный Маркер']);
        $this->makeArticle(['title' => 'Тройной---Маркер']);
        $this->makeArticle(['title' => 'Трипробела   Маркер']);

        $singleHyphen = ArticlesCatalogUrl::build(null, '-');
        $tripleHyphen = ArticlesCatalogUrl::build(null, '---');

        $this->assertSame('/s/poisk/-', $singleHyphen);
        $this->assertSame('/s/poisk/---', $tripleHyphen);

        $this->get($singleHyphen)
            ->assertOk()
            ->assertSee('Дефисный-Маркер')
            ->assertDontSee('Раздельный');

        $this->get($tripleHyphen)
            ->assertOk()
            ->assertSee('Тройной---Маркер')
            ->assertDontSee('Трипробела');
    }

    public function test_zero_search_finds_only_matching_articles_and_shows_query_caption(): void
    {
        $this->makeArticle(['title' => 'Нулевой разбор 0']);
        $this->makeArticle(['title' => 'Разбор без цифры']);

        $path = ArticlesCatalogUrl::build(null, '0');
        $this->assertSame('/s/poisk/0', $path);

        $this->get($path)
            ->assertOk()
            ->assertSee('Нулевой разбор 0')
            ->assertDontSee('Разбор без цифры')
            ->assertSee('по запросу «<strong>0</strong>»', false);
    }

    public function test_zero_search_without_matches_shows_no_results_not_empty_catalog(): void
    {
        $this->makeArticle(['title' => 'Разбор без цифры']);

        $this->get(ArticlesCatalogUrl::build(null, '0'))
            ->assertOk()
            ->assertDontSee('Разбор без цифры')
            ->assertSeeText('По вашему запросу ничего не найдено')
            ->assertDontSeeText('Пока нет опубликованных статей');
    }
}
