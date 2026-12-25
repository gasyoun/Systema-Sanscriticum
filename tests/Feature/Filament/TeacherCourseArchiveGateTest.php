<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Models\Course;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherCourseArchiveGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_archive_their_course_or_close_the_student_cabinet(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $teacher = Teacher::query()->create([
            'name' => 'Преподаватель курса',
            'email' => 'teacher-archive-gate@example.test',
        ]);
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Открытый курс',
            'slug' => 'otkrytyi-kurs-arhiva',
            'teacher_id' => $teacher->id,
            'is_active' => true,
        ]);
        $group = Group::query()->create([
            'name' => 'Группа открытого курса',
            'slug' => 'gruppa-otkrytogo-kursa',
        ]);
        $course->groups()->attach($group->id);
        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        $this->actingAs($student)
            ->get('/c/'.$course->slug)
            ->assertOk();

        $this->actingAs($teacherUser);

        Livewire::test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertDontSee('Доступен студентам в ЛК')
            ->fillForm([
                'title' => 'Открытый курс после правки',
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $course->refresh();
        $this->assertTrue($course->is_active);
        $this->assertSame('Открытый курс после правки', $course->title);

        $this->actingAs($student)
            ->get('/c/'.$course->slug)
            ->assertOk();
    }

    public function test_admin_can_still_archive_a_course(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $admin = User::factory()->create([
            'role' => Roles::ADMIN,
            'is_admin' => true,
        ]);
        $course = Course::factory()->create([
            'title' => 'Курс для админской архивации',
            'is_active' => true,
        ]);

        $this->actingAs($admin);

        Livewire::test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertSee('Доступен студентам в ЛК')
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($course->fresh()->is_active);
    }
}
