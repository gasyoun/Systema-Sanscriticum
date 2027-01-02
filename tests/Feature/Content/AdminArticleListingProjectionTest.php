<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Filament\Resources\ArticleResource\Pages\ListArticles;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class AdminArticleListingProjectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $this->freezeTime();
    }

    public function test_paginated_search_skips_long_article_bodies_but_record_lookup_still_loads_them(): void
    {
        [$category, $body, $ids] = $this->articles();

        $page = new ListArticles;
        $page->setId('fixture-articles');
        $page->tableSearch = 'Учебный указатель';
        $page->tableFilters = $this->filters($category);
        $page->mountInteractsWithTable();
        $page->bootedInteractsWithTable();
        $page->tableRecordsPerPage = 10;

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $records = $page->getTableRecords();
            $this->assertSame(11, $records->total());
            $this->assertSame(array_slice(array_reverse($ids), 0, 10), $records->getCollection()->modelKeys());

            foreach ($records->getCollection() as $record) {
                $this->assertArrayNotHasKey('body', $record->getAttributes());
                $this->assertTrue($record->relationLoaded('category'));
                $this->assertSame($category->name, $record->category->name);
            }

            $this->assertCount(3, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame($body, $page->getTableRecord((string) $ids[10])?->body);
        $page->tableSearch = 'SYNTHETIC-BODY';
        $page->flushCachedTableRecords();
        $this->assertSame(0, $page->getTableRecords()->total());

        Queue::assertNothingPushed();
    }

    public function test_admin_get_keeps_the_filtered_article_labels_order_and_links(): void
    {
        [$category] = $this->articles();

        $query = http_build_query([
            'tableSearch' => 'Учебный указатель',
            'tableFilters' => $this->filters($category),
        ]);

        $this->get('/admin/articles?'.$query)
            ->assertOk()
            ->assertSeeInOrder(['Учебный указатель 11', 'Учебный указатель 10', 'Учебный указатель 09'])
            ->assertSee('Учебный подзаголовок 11')
            ->assertSee($category->name)
            ->assertSee('href="'.url('/s/fixture-article-11').'"', false)
            ->assertSee('href="'.url('/admin/articles/fixture-article-11/edit').'"', false)
            ->assertDontSee('Учебный указатель другой рубрики')
            ->assertDontSee('Учебный указатель черновик')
            ->assertDontSee('SYNTHETIC-BODY');

        Queue::assertNothingPushed();
    }

    public function test_admin_edit_get_still_renders_the_full_article_body(): void
    {
        $article = Article::create([
            'slug' => 'fixture-edit-article',
            'title' => 'Проверка формы статьи',
            'body' => '<p>FIXTURE-EDIT-BODY</p>',
        ]);

        $this->get('/admin/articles/'.$article->slug.'/edit')
            ->assertOk()
            ->assertSee('FIXTURE-EDIT-BODY');

        Queue::assertNothingPushed();
    }

    public function test_bulk_publish_preserves_existing_publication_date(): void
    {
        $oldDate = now()->subDays(10)->startOfSecond();
        $published = Article::create([
            'slug' => 'fixture-published-date',
            'title' => 'Уже опубликованная статья',
            'body' => '<p>Текст</p>',
            'is_published' => true,
            'published_at' => $oldDate,
        ]);
        $draft = Article::create([
            'slug' => 'fixture-draft-no-date',
            'title' => 'Черновик без даты',
            'body' => '<p>Текст</p>',
            'is_published' => false,
            'published_at' => null,
        ]);

        Livewire::test(ListArticles::class)
            ->callTableBulkAction('publish', [$published, $draft])
            ->assertHasNoTableBulkActionErrors();

        $published->refresh();
        $draft->refresh();

        $this->assertSame($oldDate->format('Y-m-d H:i:s'), $published->published_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($draft->is_published);
        $this->assertNotNull($draft->published_at);
    }

    private function filters(ArticleCategory $category): array
    {
        return [
            'category_id' => ['value' => (string) $category->id],
            'is_published' => ['value' => '1'],
        ];
    }

    private function articles(): array
    {
        $category = ArticleCategory::create(['name' => 'Учебная рубрика', 'slug' => 'fixture-category']);
        $other = ArticleCategory::create(['name' => 'Другая рубрика', 'slug' => 'fixture-other']);
        $body = '<p>'.str_repeat('SYNTHETIC-BODY ', 4000).'</p>';
        $ids = [];

        for ($i = 1; $i <= 11; $i++) {
            $label = sprintf('%02d', $i);
            $ids[] = Article::create([
                'slug' => 'fixture-article-'.$label,
                'title' => 'Учебный указатель '.$label,
                'subtitle' => 'Учебный подзаголовок '.$label,
                'body' => $body,
                'category_id' => $category->id,
                'is_published' => true,
                'published_at' => now()->subMinutes(12 - $i),
            ])->id;
        }

        foreach ([
            ['черновик', $category->id, false],
            ['другой рубрики', $other->id, true],
            ['вне поиска', $category->id, true],
        ] as $i => [$label, $categoryId, $published]) {
            Article::create([
                'slug' => 'fixture-other-article-'.$i,
                'title' => ($i === 2 ? 'Синтетика ' : 'Учебный указатель ').$label,
                'body' => $body,
                'category_id' => $categoryId,
                'is_published' => $published,
                'published_at' => $published ? now() : null,
            ]);
        }

        return [$category, $body, $ids];
    }
}
