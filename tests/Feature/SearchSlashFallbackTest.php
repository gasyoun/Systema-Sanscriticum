<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SearchSlashFallbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_slash_search_uses_query_fallback_and_finds_only_matching_article(): void
    {
        $query = 'Слеш/Запрос';

        Article::create([
            'slug' => 'article-slash-query',
            'title' => $query.' — синтетическая статья',
            'excerpt' => 'Анонс.',
            'body' => '<p>Текст.</p>',
            'reading_time' => 5,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        Article::create([
            'slug' => 'article-slash-control',
            'title' => 'Слеш Запрос — контроль без слэша',
            'excerpt' => 'Анонс.',
            'body' => '<p>Текст.</p>',
            'reading_time' => 5,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        $this->get('/poisk?q='.rawurlencode($query))
            ->assertOk()
            ->assertSee($query.' — синтетическая статья')
            ->assertDontSee('Слеш Запрос — контроль без слэша');
    }

    public function test_dot_segments_stay_in_the_query_string(): void
    {
        foreach (['.', '..'] as $query) {
            $this->get('/poisk?q='.$query)->assertOk()->assertViewHas('q', $query);
        }

        $this->get('/poisk?q=...')->assertRedirect('/poisk/...');
    }

    public function test_regular_search_still_redirects_to_path_style(): void
    {
        $this->get('/poisk?q='.rawurlencode('йога'))
            ->assertStatus(301)
            ->assertRedirect('/poisk/'.rawurlencode('йога'));
    }
}
