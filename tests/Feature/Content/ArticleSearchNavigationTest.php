<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\Article;
use App\Models\ArticleCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ArticleSearchNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_search_with_a_slash_keeps_the_category_and_second_page(): void
    {
        $this->assertGuest();

        $search = 'йога/санкхья';
        $category = ArticleCategory::create(['name' => 'Йога', 'slug' => 'yoga']);
        $other = ArticleCategory::create(['name' => 'Философия', 'slug' => 'philosophy']);

        for ($i = 1; $i <= 10; $i++) {
            $this->publish('yoga-note-'.$i, 'Разбор: '.$search.', заметка '.$i, $category, $i);
        }
        $this->publish('other-yoga-note', 'Чужая рубрика: '.$search, $other, 1);

        $res = $this->get('/s?category=yoga&q='.rawurlencode($search).'&page=2')
            ->assertOk()
            ->assertSee('Разбор: '.$search.', заметка 10')
            ->assertDontSee('Разбор: '.$search.', заметка 9')
            ->assertDontSee('Чужая рубрика:')
            ->assertSee('value="'.$search.'"', false)
            ->assertSee('name="robots" content="noindex, follow"', false)
            ->assertSee('<link rel="canonical" href="'.url('/s/rubrika/yoga').'">', false);

        $params = [];
        parse_str((string) parse_url($res->viewData('articles')->url(1), PHP_URL_QUERY), $params);
        $this->assertSame('yoga', $params['category'] ?? null);
        $this->assertSame($search, $params['q'] ?? null);
        $this->assertSame('1', $params['page'] ?? null);
    }

    public function test_guest_search_with_a_slash_and_no_matches_shows_the_empty_state(): void
    {
        $this->assertGuest();

        $search = 'йога/санкхья';

        $this->get('/s?q='.rawurlencode($search))
            ->assertOk()
            ->assertSee('value="'.$search.'"', false)
            ->assertSee('По вашему запросу ничего не найдено');
    }

    public function test_guest_search_with_url_punctuation_keeps_the_category_and_second_page(): void
    {
        $this->assertGuest();
        $category = ArticleCategory::create(['name' => 'Йога', 'slug' => 'yoga']);
        $other = ArticleCategory::create(['name' => 'Философия', 'slug' => 'philosophy']);

        foreach (['санскрит?', 'санскрит #1'] as $index => $search) {
            for ($i = 1; $i <= 10; $i++) {
                $this->publish('punctuation-'.$index.'-note-'.$i, 'Разбор: '.$search.', заметка '.$i, $category, $i);
            }
            $this->publish('other-punctuation-'.$index, 'Чужая рубрика: '.$search, $other, 1);
        }
        $this->publish('without-punctuation', 'санскрит без пунктуации', $category, 3);

        foreach (['санскрит?', 'санскрит #1'] as $search) {
            $res = $this->get('/s?category=yoga&q='.rawurlencode($search).'&page=2')
                ->assertOk()
                ->assertSeeText('Разбор: '.$search.', заметка 10')
                ->assertDontSeeText('Разбор: '.$search.', заметка 9')
                ->assertDontSeeText('Чужая рубрика:')
                ->assertDontSeeText('санскрит без пунктуации')
                ->assertSee('value="'.$search.'"', false)
                ->assertSee('name="robots" content="noindex, follow"', false)
                ->assertSee('<link rel="canonical" href="'.url('/s/rubrika/yoga').'">', false);

            $articles = $res->viewData('articles');
            $this->assertSame(10, $articles->total());
            $this->assertSame(2, $articles->currentPage());
            $params = [];
            parse_str((string) parse_url($articles->url(1), PHP_URL_QUERY), $params);
            $this->assertSame('yoga', $params['category'] ?? null);
            $this->assertSame($search, $params['q'] ?? null);
            $this->assertSame('1', $params['page'] ?? null);
        }
    }

    public function test_ordinary_search_still_redirects_to_the_existing_pretty_url(): void
    {
        $this->assertGuest();
        ArticleCategory::create(['name' => 'Йога', 'slug' => 'yoga']);

        $this->get('/s?category=yoga&q=grammar+basics&page=2')
            ->assertStatus(301)
            ->assertRedirect('/s/rubrika/yoga/poisk/grammar-basics?page=2');
    }

    private function publish(string $slug, string $title, ArticleCategory $category, int $minutesAgo): void
    {
        Article::create([
            'category_id' => $category->id,
            'slug' => $slug,
            'title' => $title,
            'excerpt' => 'Короткий анонс.',
            'body' => '<p>Тело статьи.</p>',
            'reading_time' => 5,
            'is_published' => true,
            'published_at' => now()->subMinutes($minutesAgo),
        ]);
    }
}
