<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Filament\Resources\AnnouncementResource\Pages\ListAnnouncements;
use App\Models\Announcement;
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
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * H9303 — clean-code control of the two control lists whose projection was
 * narrowed (PR 5213 /admin/articles, PR 5217 /admin/announcements).
 *
 * AdminQueryBudgetTest measures list READS only. This file is its functional
 * twin: the narrowed list must keep filter, order and access intact, and the
 * editor must still receive the FULL text the list no longer loads.
 *
 * STATUS 28-12-2026 (MSI pass): NOT YET EXECUTED locally — the worktree vendor
 * bootstrap (composer install) timed out before autoload.php existed. Lint
 * clean; first execution is the CI run of this PR. Treat as draft until green.
 */
class AdminQueryBudgetCleanCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    #[Test]
    public function articles_list_keeps_filter_order_and_access_and_the_editor_gets_the_full_body(): void
    {
        [$category] = $this->articles();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        // Filter (search + two table filters) and order (published_at desc): only published
        // articles of the category, newest first — and the list carries no body.
        $query = http_build_query([
            'tableSearch' => 'H9303 указатель',
            'tableFilters' => [
                'category_id' => ['value' => (string) $category->id],
                'is_published' => ['value' => '1'],
            ],
        ]);
        $this->actingAs($admin)->get('/admin/articles?'.$query)
            ->assertOk()
            ->assertSeeInOrder(['H9303 указатель 11', 'H9303 указатель 10'])
            ->assertDontSee('H9303 указатель черновик')
            ->assertDontSee('H9303 указатель другой рубрики')
            ->assertDontSee('Синтетика вне поиска')
            ->assertDontSee('H9303-FULL-BODY');

        // The editor still receives the full text.
        $this->get('/admin/articles/h9303-article-11/edit')
            ->assertOk()
            ->assertSee('H9303-FULL-BODY');

        $this->assertRefusedForNonContentRoles('/admin/articles', '/admin/articles/h9303-article-11/edit');

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    #[Test]
    public function announcements_list_keeps_filter_order_and_access_and_the_editor_gets_the_full_text(): void
    {
        $ids = $this->announcements();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        // Order (newest first); the list carries no message text.
        $this->actingAs($admin)->get('/admin/announcements')
            ->assertOk()
            ->assertSeeInOrder(['H9303 рассылка 8', 'H9303 рассылка 1'])
            ->assertDontSee('H9303-ANNOUNCEMENT-BODY');

        // Filter (table search).
        Livewire::test(ListAnnouncements::class)
            ->searchTable('H9303 рассылка 3')
            ->assertSee('H9303 рассылка 3')
            ->assertDontSee('H9303 рассылка 8');

        // The editor still receives the full text.
        $this->get('/admin/announcements/'.$ids[7].'/edit')
            ->assertOk()
            ->assertSee('H9303-ANNOUNCEMENT-BODY');

        $this->assertRefusedForNonContentRoles('/admin/announcements', '/admin/announcements/'.$ids[7].'/edit');

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    /** Teacher, a role-less user and a guest must not open the list or the editor. */
    private function assertRefusedForNonContentRoles(string $list, string $editor): void
    {
        $teacher = User::factory()->create(['role' => Roles::TEACHER]);
        $this->actingAs($teacher)->get($list)->assertForbidden();
        $this->actingAs($teacher)->get($editor)->assertForbidden();

        $this->actingAs(User::factory()->create())->get($list)->assertForbidden();

        auth()->logout();
        $this->assertGuest();
        $this->get($list)->assertRedirect();
        $this->get($editor)->assertRedirect();
    }

    /** @return array{0: ArticleCategory, 1: ArticleCategory} */
    private function articles(): array
    {
        $category = ArticleCategory::create(['name' => 'H9303 рубрика', 'slug' => 'h9303-category']);
        $other = ArticleCategory::create(['name' => 'H9303 другая рубрика', 'slug' => 'h9303-other-category']);
        $body = '<p>'.str_repeat('H9303-FULL-BODY ', 4000).'</p>';

        for ($i = 1; $i <= 11; $i++) {
            Article::create([
                'slug' => 'h9303-article-'.sprintf('%02d', $i),
                'title' => 'H9303 указатель '.sprintf('%02d', $i),
                'subtitle' => 'H9303 подзаголовок '.$i,
                'body' => $body,
                'category_id' => $category->id,
                'is_published' => true,
                'published_at' => sprintf('2026-12-%02d 10:00:00', $i),
            ]);
        }

        foreach ([
            ['h9303-draft', 'H9303 указатель черновик', $category->id, false],
            ['h9303-other', 'H9303 указатель другой рубрики', $other->id, true],
            ['h9303-unsearched', 'Синтетика вне поиска', $category->id, true],
        ] as [$slug, $title, $categoryId, $published]) {
            Article::create([
                'slug' => $slug,
                'title' => $title,
                'body' => $body,
                'category_id' => $categoryId,
                'is_published' => $published,
                'published_at' => $published ? '2026-12-01 10:00:00' : null,
            ]);
        }

        return [$category, $other];
    }

    /** @return int[] inserted ids, 1..8 */
    private function announcements(): array
    {
        $ids = [];
        for ($i = 1; $i <= 8; $i++) {
            $ids[] = Announcement::query()->insertGetId([
                'title' => 'H9303 рассылка '.$i,
                'preview' => 'H9303 preview',
                'content' => 'H9303-ANNOUNCEMENT-BODY '.str_repeat('synthetic sample ', 1300),
                'is_published' => $i % 2 === 0,
                'send_to_email' => false,
                'send_to_telegram' => false,
                'send_to_vk' => false,
                'scheduled_at' => $i % 2 === 0 ? '2027-01-03 14:00:00' : null,
                'created_at' => '2026-12-0'.$i.' 12:00:00',
            ]);
        }

        return $ids;
    }
}
