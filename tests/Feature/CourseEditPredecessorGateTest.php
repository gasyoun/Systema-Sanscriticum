<?php

declare(strict_types=1);

namespace Tests\Feature;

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

class CourseEditPredecessorGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_course_form_hides_programme_predecessor(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertOk()
            ->assertDontSee('Начало программы')
            ->assertDontSee('С какого занятия этот поток')
            ->assertSee('Доступен студентам в ЛК');
    }

    public function test_teacher_save_cannot_point_at_a_hidden_foreign_predecessor(): void
    {
        [$teacherUser, $course, $student, $hidden] = $this->teacherCourse(withStudent: true);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->set('data.title', 'Поток после правки')
            ->set('data.predecessor_course_id', $hidden->id)
            ->set('data.continues_from_lesson', 13)
            ->call('save')
            ->assertHasNoFormErrors();

        $course->refresh();

        $this->assertSame('Поток после правки', $course->title);
        $this->assertNull($course->predecessor_course_id);
        $this->assertNull($course->continues_from_lesson);

        $cabinet = $this->actingAs($student)->get('/c/'.$course->slug);
        $cabinet->assertOk();
        $cabinet->assertDontSee('СКРЫТЫЙ-ПРЕДШЕСТВЕННИК-МАРКЕР');
        $this->get('/k/'.$hidden->slug)->assertNotFound();
    }

    public function test_admin_can_still_set_the_programme_predecessor(): void
    {
        [, $course, , $hidden] = $this->teacherCourse(withStudent: true);
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(EditCourse::class, ['record' => $course->getRouteKey()])
            ->assertSee('Начало программы')
            ->assertSee('С какого занятия этот поток')
            ->fillForm([
                'predecessor_course_id' => $hidden->id,
                'continues_from_lesson' => 13,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $course->refresh();

        $this->assertSame($hidden->id, (int) $course->predecessor_course_id);
        $this->assertSame(13, (int) $course->continues_from_lesson);
    }

    /**
     * @return array{0: User, 1: Course, 2: User|null, 3: Course}
     */
    private function teacherCourse(bool $withStudent = false): array
    {
        $teacher = Teacher::factory()->create();
        $other = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create([
            'title' => 'Поток продолжения',
            'slug' => 'prodolzhenie-potok',
            'teacher_id' => $teacher->id,
            'is_visible' => true,
            'is_active' => true,
        ]);
        $hidden = Course::factory()->create([
            'title' => 'СКРЫТЫЙ-ПРЕДШЕСТВЕННИК-МАРКЕР',
            'slug' => 'skrytyi-predshestvennik',
            'teacher_id' => $other->id,
            'is_visible' => false,
            'is_active' => true,
        ]);

        $student = null;
        if ($withStudent) {
            $group = Group::factory()->create(['name' => 'Группа продолжения']);
            $course->groups()->attach($group->id);
            $student = User::factory()->create();
            $student->groups()->attach($group->id);
        }

        return [$teacherUser, $course, $student, $hidden];
    }
}
