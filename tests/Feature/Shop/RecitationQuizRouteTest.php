<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Category;
use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecitationQuizRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_yoga_result_opens_the_nonempty_recitation_category_when_no_course_matches(): void
    {
        $this->forceNoTitleMatch();
        $category = $this->recitation();
        $course = Course::factory()->create(['title' => 'Напевный санскрит: гимны', 'is_visible' => true]);
        $course->categories()->attach($category->id);
        $unrelated = Course::factory()->create(['title' => 'История письменности', 'is_visible' => true]);

        $ctas = $this->ctas();
        $this->assertSame([
            ['label' => 'Курсы по рецитации →', 'url' => url('/online/kategoriya/recitaciia'), 'primary' => true],
            ['label' => 'Смотреть каталог', 'url' => route('shop.index'), 'primary' => false],
        ], $ctas);

        $this->get($ctas[0]['url'])->assertOk()
            ->assertSee($course->title)
            ->assertDontSee($unrelated->title);
    }

    public function test_yoga_result_keeps_a_specific_current_recommendation(): void
    {
        config(['onramp.recommendations.yoga' => 'Рецитация учебного гимна']);
        $course = Course::factory()->create(['title' => 'Рецитация учебного гимна', 'is_visible' => true]);

        $this->assertSame(
            ['label' => 'К курсу →', 'url' => route('shop.course.show', $course->slug), 'primary' => true],
            $this->ctas()[0],
        );
    }

    public function test_yoga_result_does_not_promise_a_course_or_empty_category(): void
    {
        $this->forceNoTitleMatch();
        $this->assertCatalogIsTheOnlyCta();

        $category = $this->recitation();
        Course::factory()->create(['is_visible' => false])->categories()->attach($category->id);
        $this->assertCatalogIsTheOnlyCta();
    }

    private function forceNoTitleMatch(): void
    {
        config(['onramp.recommendations.yoga' => 'Нет совпадающей рекомендации']);
    }

    private function recitation(): Category
    {
        return Category::factory()->create([
            'name' => 'Рецитация',
            'slug' => 'recitaciia',
            'is_visible' => true,
        ]);
    }

    private function ctas(): array
    {
        return $this->get(route('shop.start'))->assertOk()->viewData('quiz')['results']['yoga']['ctas'];
    }

    private function assertCatalogIsTheOnlyCta(): void
    {
        $this->assertSame([
            ['label' => 'Смотреть каталог', 'url' => route('shop.index'), 'primary' => true],
        ], $this->ctas());
    }
}
