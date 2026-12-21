<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Livewire\Shop\CourseCatalog;
use App\Models\Course;
use App\Models\Teacher;
use App\Support\ShopCatalogUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * URL каталога кодирует пробелы как ASCII-дефис, поэтому один и тот же
 * сегмент poisk может означать и пробел, и настоящий дефис. Проверяем
 * совместимость старой формы URL и буквального дефиса без правки URL.
 */
final class CourseCatalogHyphenSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_hyphenated_title_is_found_from_its_hyphen_encoded_catalog_url(): void
    {
        Course::factory()->create(['title' => 'Учебный-курс Дельта']);
        Course::factory()->create(['title' => 'УчебныйКурсДельта']);

        $this->get('/online/poisk/'.rawurlencode('Учебный-курс-Дельта'))
            ->assertOk()
            ->assertSee('Учебный-курс Дельта')
            ->assertDontSee('УчебныйКурсДельта');
    }

    public function test_legacy_url_with_spaces_encoded_as_hyphens_still_finds_spaced_title(): void
    {
        Course::factory()->create(['title' => 'Учебный курс Гамма']);

        $this->get('/online/poisk/'.rawurlencode('Учебный-курс-Гамма'))
            ->assertOk()
            ->assertSee('Учебный курс Гамма');
    }

    public function test_hyphen_and_space_are_equivalent_but_not_removed(): void
    {
        Course::factory()->create(['title' => 'Учебный-курс Альфа']);
        Course::factory()->create(['title' => 'Учебный курс Альфа']);
        Course::factory()->create(['title' => 'УчебныйКурсАльфа']);

        Livewire::test(CourseCatalog::class)
            ->set('search', 'Учебный-курс Альфа')
            ->assertSee('Учебный-курс Альфа')
            ->assertSee('Учебный курс Альфа')
            ->assertDontSee('УчебныйКурсАльфа');
    }

    public function test_hyphen_normalization_applies_to_both_teacher_search_branches(): void
    {
        $primary = Teacher::factory()->create(['name' => 'Анна-Мария Основная']);
        $coTeacher = Teacher::factory()->create(['name' => 'Анна-Мария Соведущая']);

        Course::factory()->create([
            'title' => 'Курс основной преподавательницы',
            'teacher_id' => $primary->id,
        ]);
        $coTaught = Course::factory()->create(['title' => 'Курс со-преподавательницы']);
        $coTaught->teachers()->attach($coTeacher);

        Livewire::test(CourseCatalog::class)
            ->set('search', 'Анна Мария')
            ->assertSee('Курс основной преподавательницы')
            ->assertSee('Курс со-преподавательницы');
    }

    public function test_hyphen_only_search_keeps_literal_matching_and_does_not_widen_results(): void
    {
        Course::factory()->create(['title' => 'Дефисный-Маркер']);
        Course::factory()->create(['title' => 'Раздельный Маркер']);
        Course::factory()->create(['title' => 'Тройной---Маркер']);
        Course::factory()->create(['title' => 'Трипробела   Маркер']);

        Livewire::test(CourseCatalog::class)
            ->set('search', '-')
            ->assertSee('Дефисный-Маркер')
            ->assertSee('Тройной---Маркер')
            ->assertDontSee('Раздельный')
            ->set('search', '---')
            ->assertSee('Тройной---Маркер')
            ->assertDontSee('Трипробела');
    }

    public function test_hyphen_only_search_url_from_catalog_builder_preserves_hyphens(): void
    {
        Course::factory()->create(['title' => 'Дефисный-Маркер']);
        Course::factory()->create(['title' => 'Раздельный Маркер']);
        Course::factory()->create(['title' => 'Тройной---Маркер']);
        Course::factory()->create(['title' => 'Трипробела   Маркер']);

        $singleHyphen = ShopCatalogUrl::build(search: '-');
        $tripleHyphen = ShopCatalogUrl::build(search: '---');

        $this->assertSame('/online/poisk/-', $singleHyphen);
        $this->assertSame('/online/poisk/---', $tripleHyphen);

        $this->get($singleHyphen)
            ->assertOk()
            ->assertSee('Дефисный-Маркер')
            ->assertSee('Тройной---Маркер')
            ->assertDontSee('Раздельный');

        $this->get($tripleHyphen)
            ->assertOk()
            ->assertSee('Тройной---Маркер')
            ->assertDontSee('Трипробела');
    }
}
