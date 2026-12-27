<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\ScheduleResource\Pages\CreateSchedule;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TeacherScheduleGroupGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_open_a_class_to_every_student_by_leaving_the_group_empty(): void
    {
        [$teacher, $course, $group] = $this->teacherCourse();
        $outsider = User::factory()->create(['is_admin' => false]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacher)
            ->test(CreateSchedule::class)
            ->fillForm([
                'title' => 'Занятие без группы',
                'start' => now()->addDay()->format('Y-m-d H:i:s'),
                'course_id' => $course->id,
                'link' => 'https://zoom.us/j/ungrouped-teacher',
            ])
            ->call('create')
            ->assertHasFormErrors(['group_id']);

        $this->assertSame(0, Schedule::query()->where('title', 'Занятие без группы')->count());

        $this->actingAs($outsider)
            ->get('/calendar')
            ->assertOk()
            ->assertDontSee('Занятие без группы');

        $this->assertNotNull($group->id);
    }

    public function test_teacher_cannot_attach_a_class_to_another_course_group(): void
    {
        [$teacher, $course] = $this->teacherCourse();
        $foreignTeacher = Teacher::create(['name' => 'Чужой', 'email' => 'foreign-sched@example.test']);
        $foreignCourse = Course::factory()->create(['teacher_id' => $foreignTeacher->id, 'title' => 'Чужой курс расписания']);
        $foreignGroup = Group::create(['name' => 'Чужая группа расписания', 'slug' => 'foreign-sched-g', 'status' => 'active']);
        $foreignCourse->groups()->attach($foreignGroup->id);
        $foreignStudent = User::factory()->create(['is_admin' => false]);
        $foreignGroup->users()->attach($foreignStudent->id);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacher)
            ->test(CreateSchedule::class)
            ->fillForm([
                'title' => 'Занятие в чужой группе',
                'start' => now()->addDay()->format('Y-m-d H:i:s'),
                'course_id' => $course->id,
                'group_id' => $foreignGroup->id,
                'link' => 'https://zoom.us/j/foreign-group-teacher',
            ])
            ->call('create')
            ->assertHasFormErrors(['group_id']);

        $this->assertSame(0, Schedule::query()->where('title', 'Занятие в чужой группе')->count());

        $this->actingAs($foreignStudent)
            ->get('/calendar')
            ->assertOk()
            ->assertDontSee('Занятие в чужой группе');
    }

    public function test_teacher_can_schedule_a_group_of_their_own_course(): void
    {
        [$teacher, $course, $group] = $this->teacherCourse();
        $student = User::factory()->create(['is_admin' => false]);
        $group->users()->attach($student->id);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacher)
            ->test(CreateSchedule::class)
            ->fillForm([
                'title' => 'Своё занятие группы',
                'start' => now()->addDay()->format('Y-m-d H:i:s'),
                'course_id' => $course->id,
                'group_id' => $group->id,
                'link' => 'https://zoom.us/j/own-group-teacher',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $schedule = Schedule::query()->where('title', 'Своё занятие группы')->first();
        $this->assertNotNull($schedule);
        $this->assertSame($group->id, (int) $schedule->group_id);

        $this->actingAs($student)
            ->get(route('class.join', $schedule))
            ->assertRedirect('https://zoom.us/j/own-group-teacher');
    }

    public function test_admin_can_still_create_a_groupless_open_class(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $student = User::factory()->create(['is_admin' => false]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(CreateSchedule::class)
            ->fillForm([
                'title' => 'Открытое занятие без группы',
                'start' => now()->addDay()->format('Y-m-d H:i:s'),
                'link' => 'https://zoom.us/j/admin-open-class',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $schedule = Schedule::query()->where('title', 'Открытое занятие без группы')->first();
        $this->assertNotNull($schedule);
        $this->assertNull($schedule->group_id);

        $this->actingAs($student)
            ->get(route('class.join', $schedule))
            ->assertRedirect('https://zoom.us/j/admin-open-class');
    }

    /** @return array{0: User, 1: Course, 2: Group} */
    private function teacherCourse(): array
    {
        $card = Teacher::create(['name' => 'Свой', 'email' => 'own-sched@example.test']);
        $course = Course::factory()->create(['teacher_id' => $card->id, 'title' => 'Свой курс расписания']);
        $group = Group::create(['name' => 'Своя группа расписания', 'slug' => 'own-sched-g', 'status' => 'active']);
        $course->groups()->attach($group->id);
        $teacher = User::factory()->create([
            'role' => Roles::TEACHER,
            'is_admin' => false,
            'teacher_id' => $card->id,
        ]);

        return [$teacher, $course, $group];
    }
}
