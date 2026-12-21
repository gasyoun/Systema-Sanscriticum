<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class GlobalSearchZeroSubtitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_only_subtitle_is_searchable_and_visible_without_category(): void
    {
        Article::create([
            'category_id' => null,
            'slug' => 'article-zero-subtitle',
            'title' => 'Заметка без цифры в заголовке',
            'subtitle' => '0',
            'excerpt' => 'Анонс без цифры.',
            'body' => '<p>Текст.</p>',
            'reading_time' => 5,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        Article::create([
            'category_id' => null,
            'slug' => 'article-without-zero',
            'title' => 'Контрольная заметка без совпадения',
            'subtitle' => 'Подзаголовок без цифры',
            'excerpt' => 'Анонс без цифры.',
            'body' => '<p>Текст.</p>',
            'reading_time' => 5,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        $this->get('/poisk/0')
            ->assertOk()
            ->assertSee('Заметка без цифры в заголовке')
            ->assertDontSee('Контрольная заметка без совпадения')
            ->assertSee('<span class="block text-xs text-slate-400 mt-1">0</span>', false);
    }
}
