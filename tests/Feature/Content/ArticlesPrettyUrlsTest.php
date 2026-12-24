<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\Article;
use App\Models\ArticleCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * /s каталог статей: словесные пути вместо ?category=/?q= (H3093-паттерн,
 * расширен со /online на /s). Покрывает App\Support\ArticlesCatalogUrl +
 * ArticleController::index facet-ветку.
 */
class ArticlesPrettyUrlsTest extends TestCase
{
    use RefreshDatabase;

    private function makeArticle(array $attrs = []): Article
    {
        return Article::create(array_merge([
            'slug' => 'article-'.Str::lower(Str::random(8)),
            'title' => 'Grammar Basics Zzz',
            'excerpt' => 'Короткий анонс.',
            'body' => '<p>Тело статьи.</p>',
            'reading_time' => 5,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ], $attrs));
    }

    public function test_unfiltered_article_archive_reuses_the_pagination_total(): void
    {
        $grammar = ArticleCategory::create(['name' => 'Грамматика', 'slug' => 'grammatika']);
        $this->makeArticle(['category_id' => $grammar->id, 'title' => 'Sutra notes']);
        $this->makeArticle(['category_id' => null, 'title' => 'Uncategorized notes']);
        $this->makeArticle(['is_published' => false, 'title' => 'Draft notes']);
        $this->makeArticle(['published_at' => now()->addDay(), 'title' => 'Future notes']);
        for ($i = 1; $i <= 8; $i++) {
            $this->makeArticle(['title' => "Other notes {$i}"]);
        }

        foreach ([
            ['/s', 1, 9],
            ['/s?page=2', 1, 1],
            ['/s/poisk/sutra', 2, 1],
            ['/s/rubrika/grammatika', 2, 1],
        ] as [$path, $expectedCountQueries, $cardCount]) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $html = $this->get($path)->assertOk()->getContent();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $counts = array_filter($queries, static fn (array $query): bool => preg_match('/^select count\(\*\) as aggregate from articles\b/i', str_replace(['"', '`'], '', $query['query'])) === 1);
            $crawler = new Crawler($html);
            $this->assertSame('10', $crawler->filter('.category-list li:first-child .count')->text());
            $this->assertCount($cardCount, $crawler->filter('.articles-grid .article-card'));
            $this->assertStringNotContainsString('Draft notes', $html);
            $this->assertStringNotContainsString('Future notes', $html);
            $this->assertCount($expectedCountQueries, $counts, $path.' duplicate article count: '.json_encode(array_column($counts, 'query')));
        }
    }

    public function test_bare_index_is_indexable_and_self_canonical(): void
    {
        $html = $this->get('/s')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="'.url('/s').'">', $html);
        $this->assertStringContainsString('name="robots" content="index, follow"', $html);
    }

    public function test_category_path_shows_only_matching_articles_and_is_indexable(): void
    {
        $grammar = ArticleCategory::create(['name' => 'Грамматика', 'slug' => 'grammatika']);
        $other = ArticleCategory::create(['name' => 'Философия', 'slug' => 'filosofiia']);

        $this->makeArticle(['title' => 'Grammar Article Zzz', 'category_id' => $grammar->id]);
        $this->makeArticle(['title' => 'Philosophy Article Yyy', 'category_id' => $other->id]);

        $html = $this->get('/s/rubrika/grammatika')
            ->assertOk()
            ->assertSee('Grammar Article Zzz')
            ->assertDontSee('Philosophy Article Yyy')
            ->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="'.url('/s/rubrika/grammatika').'">', $html);
        $this->assertStringContainsString('name="robots" content="index, follow"', $html);
    }

    public function test_legacy_category_query_redirects_to_pretty_path(): void
    {
        ArticleCategory::create(['name' => 'Грамматика', 'slug' => 'grammatika']);

        $this->get('/s?category=grammatika')
            ->assertRedirect('/s/rubrika/grammatika')
            ->assertStatus(301);
    }

    public function test_legacy_search_query_redirects_to_pretty_path(): void
    {
        $this->get('/s?q=grammar+basics')
            ->assertRedirect('/s/poisk/grammar-basics')
            ->assertStatus(301);
    }

    public function test_search_facet_is_not_indexable_and_folds_canonical_to_bare_index(): void
    {
        $this->makeArticle(['title' => 'Grammar Article Zzz']);

        $html = $this->get('/s/poisk/grammar')->assertOk()->getContent();

        $this->assertStringContainsString('name="robots" content="noindex, follow"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/s').'">', $html);
    }

    public function test_category_combined_with_search_folds_canonical_to_category_only(): void
    {
        $grammar = ArticleCategory::create(['name' => 'Грамматика', 'slug' => 'grammatika']);

        $html = $this->get('/s/rubrika/grammatika/poisk/basics')->assertOk()->getContent();

        $this->assertStringContainsString('name="robots" content="noindex, follow"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/s/rubrika/grammatika').'">', $html);
    }

    public function test_unknown_category_slug_is_a_real_404(): void
    {
        $this->get('/s/rubrika/does-not-exist')->assertNotFound();
    }

    public function test_unknown_facet_keyword_is_a_real_404(): void
    {
        $this->get('/s/bogus/x')->assertNotFound();
    }

    public function test_pagination_still_works_appended_to_pretty_path(): void
    {
        $grammar = ArticleCategory::create(['name' => 'Грамматика', 'slug' => 'grammatika']);
        for ($i = 1; $i <= 10; $i++) {
            $this->makeArticle(['title' => "Grammar Article {$i}", 'category_id' => $grammar->id]);
        }

        $this->get('/s/rubrika/grammatika?page=2')->assertOk();
    }

    public function test_stale_page_links_to_first_page_without_resetting_filters(): void
    {
        $grammar = ArticleCategory::create(['name' => 'Грамматика', 'slug' => 'grammatika']);
        $other = ArticleCategory::create(['name' => 'Философия', 'slug' => 'filosofiia']);
        $this->makeArticle(['title' => 'Notes on sutra', 'category_id' => $grammar->id]);
        $this->makeArticle(['title' => 'Notes on music', 'category_id' => $grammar->id]);
        $this->makeArticle(['title' => 'Other sutra article', 'category_id' => $other->id]);

        $path = '/s/rubrika/grammatika/poisk/sutra';
        $html = $this->get($path.'?page=2')->assertOk()
            ->assertSeeText('На этой странице нет статей')
            ->assertDontSeeText('По вашему запросу ничего не найдено')
            ->getContent();
        $link = (new Crawler($html))->selectLink('К первой странице результатов');
        $this->assertCount(1, $link);
        $href = $link->attr('href');
        $this->assertSame(url($path).'?page=1', $href);

        $this->get($href)->assertOk()
            ->assertSeeText('Notes on sutra')
            ->assertDontSeeText('Notes on music')
            ->assertDontSeeText('Other sutra article');
    }

    public function test_empty_search_does_not_offer_return_to_first_page(): void
    {
        $this->makeArticle(['title' => 'Notes on sutra']);

        $this->get('/s/poisk/unmatchedterm?page=2')->assertOk()
            ->assertSeeText('По вашему запросу ничего не найдено')
            ->assertDontSeeText('К первой странице результатов');
    }

    public function test_article_category_badge_links_to_its_archive(): void
    {
        $grammar = ArticleCategory::create(['name' => 'Грамматика', 'slug' => 'grammatika']);
        $article = $this->makeArticle(['category_id' => $grammar->id]);

        $html = $this->get(route('articles.show', $article->slug))->assertOk()->getContent();
        $badge = (new Crawler($html))->filter('a.article-hero__badge');
        $this->assertCount(1, $badge);
        $this->assertSame('Грамматика', $badge->text());
        $href = $badge->attr('href');
        $this->assertSame(url('/s/rubrika/grammatika'), $href);

        $this->get($href)->assertOk()->assertSeeText($article->title);
    }
}
