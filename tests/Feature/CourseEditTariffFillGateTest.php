<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Models\Course;
use App\Models\Tariff;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseEditTariffFillGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_edit_form_omits_unpublished_tariff_prices(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$course, $teacher] = $this->courseWithTariffs();

        $page = Livewire::actingAs($teacher)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()]);

        $html = $page->html();
        $this->assertStringNotContainsString('91919', $html);
        $this->assertStringNotContainsString('82828', $html);
        $this->assertArrayNotHasKey('tariffs', $page->get('data'));

        $shop = $this->get('/k/'.$course->slug);
        $shop->assertOk();
        $this->assertStringNotContainsString('91919', $shop->getContent());
    }

    public function test_teacher_save_keeps_existing_tariffs(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$course, $teacher, $active, $inactive] = $this->courseWithTariffs();

        Livewire::actingAs($teacher)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->fillForm(['title' => 'Курс после правки учителя'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Курс после правки учителя', $course->fresh()->title);
        $this->assertSame(3, $course->tariffs()->count());
        $this->assertSame(5000, (int) $active->fresh()->price);
        $this->assertSame(91919, (int) $inactive->fresh()->price);
        $this->assertFalse((bool) $inactive->fresh()->is_active);
    }

    public function test_admin_edit_form_still_shows_unpublished_tariff_prices(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$course] = $this->courseWithTariffs();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        $html = Livewire::actingAs($admin)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->html();

        $this->assertStringContainsString('91919', $html);
        $this->assertStringContainsString('82828', $html);
    }

    /**
     * @return array{0: Course, 1: User, 2: Tariff, 3: Tariff}
     */
    private function courseWithTariffs(): array
    {
        $profile = Teacher::factory()->create();
        $course = Course::factory()->create([
            'title' => 'Курс тарифов',
            'slug' => 'course-edit-tariff-fill',
            'teacher_id' => $profile->id,
            'is_visible' => true,
            'is_active' => true,
        ]);
        $active = Tariff::factory()->create([
            'course_id' => $course->id,
            'title' => 'Активный тариф',
            'type' => 'full',
            'price' => 5000,
            'is_active' => true,
        ]);
        $inactive = Tariff::factory()->create([
            'course_id' => $course->id,
            'title' => 'Выключенный тариф',
            'type' => 'full',
            'price' => 91919,
            'is_active' => false,
        ]);
        Tariff::factory()->create([
            'course_id' => $course->id,
            'title' => 'Скрытая цена записи',
            'type' => 'full',
            'price' => 82828,
            'is_active' => false,
        ]);

        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $profile->id,
        ]);

        return [$course, $teacher, $active, $inactive];
    }
}
