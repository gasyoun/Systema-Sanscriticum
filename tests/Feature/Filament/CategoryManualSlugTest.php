<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ArticleCategoryResource\Pages\CreateArticleCategory;
use App\Filament\Resources\ArticleCategoryResource\Pages\EditArticleCategory;
use App\Filament\Resources\CategoryResource\Pages\CreateCategory;
use App\Filament\Resources\CategoryResource\Pages\EditCategory;
use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\Category;
use App\Models\Course;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CategoryManualSlugTest extends TestCase
{
    use RefreshDatabase;

    public static function pages(): array
    {
        return [
            'article category' => [CreateArticleCategory::class, EditArticleCategory::class, ArticleCategory::class, '/s/rubrika/'],
            'course category' => [CreateCategory::class, EditCategory::class, Category::class, '/online/kategoriya/'],
        ];
    }

    #[DataProvider('pages')]
    public function test_manual_category_address_survives_title_corrections(
        string $createPage,
        string $editPage,
        string $model,
        string $prefix,
    ): void {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $this->actingAs($admin);

        $slug = 'chosen-category-address';
        $form = Livewire::test($createPage)
            ->fillForm(['name' => 'Fixture initial label'])->assertFormSet(['slug' => 'fixture-initial-label'])
            ->fillForm(['name' => 'Fixture second label'])->assertFormSet(['slug' => 'fixture-second-label'])
            ->fillForm(['slug' => $slug])->assertFormSet(['slug' => $slug])
            ->fillForm(['name' => 'Fixture corrected label']);
        $this->assertSame($slug, $form->instance()->data['slug']);
        $form->call('create')->assertHasNoFormErrors();

        $category = $model::where('name', 'Fixture corrected label')->sole();
        $this->assertSame($slug, $category->slug);
        $title = 'Синтетический материал выбранной категории';
        if ($category instanceof ArticleCategory) {
            Article::create([
                'category_id' => $category->id,
                'title' => $title,
                'slug' => 'fixture-category-article',
                'body' => '<p>Учебная статья.</p>',
                'is_published' => true,
                'published_at' => now()->subMinute(),
            ]);
        } else {
            Course::factory()->live()->create(['title' => $title])->categories()->attach($category);
        }

        $url = $prefix.$slug;
        auth()->logout();
        $this->get($url)->assertOk()->assertSeeText($title);

        // Renaming an existing category has always kept its published address.
        $this->actingAs($admin);
        Livewire::test($editPage, ['record' => $category->getRouteKey()])
            ->assertFormSet(['slug' => $slug])
            ->fillForm(['name' => 'Fixture final label'])->assertFormSet(['slug' => $slug])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame($slug, $category->refresh()->slug);
        $this->assertSame('Fixture final label', $category->name);
        auth()->logout();
        $this->get($url)->assertOk()->assertSeeText($title);

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
