<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Livewire\Shop\CourseCatalog;
use App\Models\Category;
use App\Models\Course;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * /online каталог: словесные пути вместо query string (H3xxx —
 * /online?cat[0]=3 читался как плохой SEO-слаг). Покрывает
 * App\Support\ShopCatalogUrl + ShopController::index facet-ветку.
 */
class CatalogPrettyUrlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_livewire_search_share_link_preserves_a_literal_hyphen(): void
    {
        $term = 'Бхагавад-гита';
        $matching = Course::factory()->create(['title' => 'Текст: Бхагавад-гита']);
        $nonMatching = Course::factory()->create(['title' => 'Курс о Бхагавад гита']);

        $catalog = Livewire::test(CourseCatalog::class)
            ->set('search', $term)
            ->assertSee($matching->title)
            ->assertDontSee($nonMatching->title);

        $expression = $catalog->effects['xjs'][0]['expression'];
        $this->assertMatchesRegularExpression('/^history\.replaceState\(history\.state, "", (.+)\)$/', $expression);
        preg_match('/^history\.replaceState\(history\.state, "", (.+)\)$/', $expression, $parts);
        $path = json_decode($parts[1], true, flags: JSON_THROW_ON_ERROR);
        // Browser navigation percent-encodes non-ASCII path segments.
        $path = implode('/', array_map('rawurlencode', explode('/', $path)));

        $this->get($path)
            ->assertOk()
            ->assertViewHas('initialSearch', $term)
            ->assertSee($matching->title)
            ->assertDontSee($nonMatching->title)
            ->assertSee('<link rel="canonical" href="'.url('/online').'">', false);

        $this->get('/online/poisk/'.rawurlencode($term))
            ->assertOk()
            ->assertViewHas('initialSearch', 'Бхагавад гита')
            ->assertSee($nonMatching->title)
            ->assertDontSee($matching->title);
    }

    public function test_exact_search_legacy_query_redirects_once_and_rejects_mixed_search_facets(): void
    {
        $term = 'Тест/раздел? часть #2';
        $redirect = $this->get('/online?q='.rawurlencode($term))->assertStatus(301);
        $path = $redirect->headers->get('Location');

        $this->assertStringContainsString('/online/poisk-tekst/', $path);
        $this->get($path)->assertOk()->assertViewHas('initialSearch', $term);
        $this->get($path.'/poisk/other')->assertNotFound();
        $this->get('/online/poisk-tekst/A')->assertNotFound();

        $withBackslash = 'слово\\форма';
        $backslashRedirect = $this->get('/online?q='.rawurlencode($withBackslash))->assertStatus(301);
        $backslashPath = $backslashRedirect->headers->get('Location');
        $this->assertStringContainsString('/online/poisk-tekst/', $backslashPath);
        $this->get($backslashPath)->assertOk()->assertViewHas('initialSearch', $withBackslash);
    }

    public function test_bare_catalog_is_indexable_and_self_canonical(): void
    {
        $html = $this->get('/online')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="'.url('/online').'">', $html);
        $this->assertStringContainsString('name="robots" content="index, follow"', $html);
    }

    public function test_category_path_shows_only_matching_courses_and_is_indexable(): void
    {
        $grammar = Category::factory()->create(['slug' => 'grammatika']);
        $other = Category::factory()->create(['slug' => 'hindi']);

        $matching = Course::factory()->create(['title' => 'Grammar Course Zzz']);
        $matching->categories()->attach($grammar->id);

        $nonMatching = Course::factory()->create(['title' => 'Hindi Course Yyy']);
        $nonMatching->categories()->attach($other->id);

        $html = $this->get('/online/kategoriya/grammatika')
            ->assertOk()
            ->assertSee('Grammar Course Zzz')
            ->assertDontSee('Hindi Course Yyy')
            ->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="'.url('/online/kategoriya/grammatika').'">', $html);
        $this->assertStringContainsString('name="robots" content="index, follow"', $html);
    }

    public function test_legacy_category_query_string_redirects_to_pretty_path(): void
    {
        $category = Category::factory()->create(['slug' => 'grammatika']);

        $this->get('/online?cat[0]='.$category->id)
            ->assertRedirect('/online/kategoriya/grammatika')
            ->assertStatus(301);
    }

    public function test_legacy_format_and_search_query_redirect_to_pretty_path(): void
    {
        $this->get('/online?format=live')
            ->assertRedirect('/online/format/live')
            ->assertStatus(301);

        $this->get('/online?q=grammar+basics')
            ->assertRedirect('/online/poisk/grammar-basics')
            ->assertStatus(301);
    }

    public function test_legacy_teacher_query_redirects_to_percent_encoded_pretty_path(): void
    {
        $teacher = Teacher::factory()->create(['name' => 'Толчельников Иван Евгеньевич']);

        // Location обязан быть percent-encoded: сырая кириллица в Location не
        // матчится facets-роутом (прод 02-10-2026: клик «?teacher=N» → 301 на
        // сырой путь → 404), закодированный путь резолвится в 200.
        $expected = '/online/prepodavatel/'.rawurlencode('Толчельников-Иван-Евгеньевич');

        $this->get('/online?teacher='.$teacher->id)
            ->assertRedirect($expected)
            ->assertStatus(301);
    }

    public function test_encoded_teacher_pretty_path_resolves_teacher_catalog(): void
    {
        Teacher::factory()->create(['name' => 'Толчельников Иван Евгеньевич']);

        // Тот же путь, что уходит в Location редиректа, должен открывать каталог.
        $encoded = implode('/', array_map(
            'rawurlencode',
            explode('/', '/online/prepodavatel/Толчельников-Иван-Евгеньевич'),
        ));

        $this->get($encoded)->assertOk();
    }

    public function test_format_only_facet_is_not_indexable_and_folds_canonical_to_bare_catalog(): void
    {
        $html = $this->get('/online/format/live')->assertOk()->getContent();

        $this->assertStringContainsString('name="robots" content="noindex, follow"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/online').'">', $html);
    }

    public function test_category_combined_with_format_is_not_indexable_and_folds_to_category_only(): void
    {
        $category = Category::factory()->create(['slug' => 'grammatika']);

        $html = $this->get('/online/kategoriya/grammatika/format/live')->assertOk()->getContent();

        $this->assertStringContainsString('name="robots" content="noindex, follow"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/online/kategoriya/grammatika').'">', $html);
    }

    public function test_teacher_facet_resolves_by_name_and_filters_courses(): void
    {
        $teacher = Teacher::factory()->create(['name' => 'Иван Петров']);
        $course = Course::factory()->create(['title' => 'Taught Course Www', 'teacher_id' => $teacher->id]);
        $other = Course::factory()->create(['title' => 'Other Teacher Course Vvv']);

        $this->get('/online/prepodavatel/Иван-Петров')
            ->assertOk()
            ->assertSee('Taught Course Www')
            ->assertDontSee('Other Teacher Course Vvv');
    }

    public function test_unknown_category_slug_is_a_real_404(): void
    {
        $this->get('/online/kategoriya/does-not-exist')->assertNotFound();
    }

    public function test_unknown_facet_keyword_is_a_real_404(): void
    {
        $this->get('/online/bogus/x')->assertNotFound();
    }

    public function test_unknown_teacher_name_is_a_real_404(): void
    {
        $this->get('/online/prepodavatel/Nobody-Here')->assertNotFound();
    }
}
