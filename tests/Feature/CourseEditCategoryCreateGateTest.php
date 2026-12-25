<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\CreateCourse;
use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Models\Category;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseEditCategoryCreateGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_create_a_catalog_category_from_course_edit(): void
    {
        [$teacherUser, $course, $existing] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk();

        try {
            $page->callFormComponentAction('categories', 'createOption', data: [
                'name' => 'КАТЕГОРИЯ-ПРЕПОДАВАТЕЛЯ',
                'slug' => 'kategoriya-prepodavatelya-gate',
                'icon' => 'fa-om',
                'color' => '#112233',
            ]);
        } catch (\Throwable) {
            // The create action is absent for a teacher. A refused call must not write a category.
        }

        $this->assertNull(Category::query()->where('slug', 'kategoriya-prepodavatelya-gate')->first());
        $this->assertSame([$existing->id], $course->fresh()->categories()->pluck('categories.id')->all());

        $this->get('/online')
            ->assertOk()
            ->assertDontSee('КАТЕГОРИЯ-ПРЕПОДАВАТЕЛЯ');
    }

    public function test_teacher_can_still_attach_an_existing_category(): void
    {
        [$teacherUser, $course, $existing] = $this->teacherCourse();
        $other = Category::query()->create([
            'name' => 'Другая тема',
            'slug' => 'drugaya-tema-gate',
            'is_visible' => true,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->set('data.categories', [$existing->id, $other->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing(
            [$existing->id, $other->id],
            $course->fresh()->categories()->pluck('categories.id')->all(),
        );
    }

    public function test_admin_can_still_create_a_category_from_the_course_form(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(CreateCourse::class)
            ->assertOk()
            ->callFormComponentAction('categories', 'createOption', data: [
                'name' => 'Админская тема',
                'slug' => 'adminskaya-tema-gate',
                'icon' => 'fa-om',
                'color' => '#112233',
            ])
            ->assertHasNoFormComponentActionErrors();

        $this->assertDatabaseHas(Category::class, [
            'slug' => 'adminskaya-tema-gate',
            'name' => 'Админская тема',
        ]);
    }

    /** @return array{0: User, 1: Course, 2: Category} */
    private function teacherCourse(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $existing = Category::query()->create([
            'name' => 'Существующая',
            'slug' => 'sushchestvuyushchaya-gate',
            'is_visible' => true,
        ]);
        $course = Course::factory()->create([
            'title' => 'Курс категорий',
            'slug' => 'kurs-kategoriy-gate',
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);
        $course->categories()->attach($existing->id);

        return [$teacherUser, $course, $existing];
    }
}
