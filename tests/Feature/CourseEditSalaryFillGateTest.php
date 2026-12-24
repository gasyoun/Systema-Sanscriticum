<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Models\Course;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourseEditSalaryFillGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_co_teacher_edit_form_omits_another_teachers_salary(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$course, $coUser] = $this->courseWithCoTeacher();

        $page = Livewire::actingAs($coUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()]);

        $html = $page->html();
        $this->assertStringNotContainsString('4141', $html);
        $this->assertStringNotContainsString('7777', $html);
        $this->assertEmpty($page->get('data')['salary_value'] ?? null);
        $this->assertEmpty($page->get('data')['co_teachers'] ?? null);
    }

    public function test_teacher_save_keeps_the_co_teacher_salary(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$course, , $primaryUser, $co] = $this->courseWithCoTeacher();

        Livewire::actingAs($primaryUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->fillForm(['title' => 'Курс после правки учителя'])
            ->call('save')
            ->assertHasNoFormErrors();

        $course->refresh();
        $this->assertSame('Курс после правки учителя', $course->title);
        $this->assertSame(4141, (int) $course->salary_value);
        $pivot = $course->teachers()->whereKey($co->id)->first();
        $this->assertNotNull($pivot);
        $this->assertSame(7777, (int) $pivot->pivot->salary_value);
    }

    public function test_admin_edit_form_still_shows_course_salary(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$course] = $this->courseWithCoTeacher();
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        $page = Livewire::actingAs($admin)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()]);

        $html = $page->html();
        $this->assertStringContainsString('4141', $html);
        $this->assertStringContainsString('7777', $html);
        $this->assertSame(4141, (int) $page->get('data')['salary_value']);
    }

    /**
     * @return array{0: Course, 1: User, 2: User, 3: Teacher}
     */
    private function courseWithCoTeacher(): array
    {
        $primary = Teacher::factory()->create(['name' => 'Основной']);
        $co = Teacher::factory()->create(['name' => 'Сопрепод']);
        $course = Course::factory()->create([
            'title' => 'Курс ставки',
            'teacher_id' => $primary->id,
            'salary_type' => 'percent',
            'salary_value' => 4141,
        ]);
        $course->teachers()->sync([
            $co->id => ['salary_type' => 'percent', 'salary_value' => 7777],
        ]);

        $coUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $co->id,
        ]);
        $primaryUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $primary->id,
        ]);

        return [$course, $coUser, $primaryUser, $co];
    }
}
