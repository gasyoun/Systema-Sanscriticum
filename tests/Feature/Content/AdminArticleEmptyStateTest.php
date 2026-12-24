<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminArticleEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_empty_state_distinguishes_no_articles_from_no_matching_articles(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $this->get('/admin/articles')->assertOk()
            ->assertSeeText('Статей пока нет')
            ->assertSeeText('Создайте первую статью')
            ->assertDontSeeText('Статьи по выбранным условиям не найдены');

        $category = ArticleCategory::create(['name' => 'Fixture category', 'slug' => 'fixture-category']);
        $emptyCategory = ArticleCategory::create(['name' => 'Fixture empty category', 'slug' => 'fixture-empty-category']);
        $article = Article::create([
            'slug' => 'fixture-article',
            'title' => 'Fixture matching article',
            'body' => '<p>Fixture content</p>',
            'category_id' => $category->id,
            'is_published' => true,
            'published_at' => now(),
        ]);

        foreach ([
            ['tableSearch' => 'unmatched fixture phrase'],
            ['tableFilters' => ['category_id' => ['value' => (string) $emptyCategory->id]]],
            ['tableFilters' => ['is_published' => ['value' => '0']]],
        ] as $query) {
            $this->get('/admin/articles?'.http_build_query($query))->assertOk()
                ->assertSeeText('Статьи по выбранным условиям не найдены')
                ->assertSeeText('Измените поисковый запрос или сбросьте фильтры.')
                ->assertDontSeeText('Статей пока нет')
                ->assertDontSeeText('Создайте первую статью')
                ->assertDontSeeText($article->title);
        }

        foreach ([
            [],
            ['tableSearch' => 'matching article'],
            ['tableFilters' => ['category_id' => ['value' => (string) $category->id]]],
            ['tableFilters' => ['is_published' => ['value' => '1']]],
        ] as $query) {
            $this->get('/admin/articles?'.http_build_query($query))->assertOk()
                ->assertSeeText($article->title)
                ->assertDontSeeText('Статей пока нет')
                ->assertDontSeeText('Статьи по выбранным условиям не найдены');
        }

        $this->assertSame(1, Article::count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
