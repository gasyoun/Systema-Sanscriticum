<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\LessonResource\Pages\CreateLesson;
use App\Filament\Resources\LessonResource\Pages\EditLesson;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LessonGroupCourseGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_save_a_lesson_on_a_group_from_another_course(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();
        $foreignGroup = $this->foreignGroup();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(CreateLesson::class)
            ->fillForm($this->lessonForm($course, $foreignGroup->id, 'Чужая группа урока'))
            ->call('create')
            ->assertHasFormErrors(['group_id']);

        $this->assertDatabaseMissing('lessons', [
            'course_id' => $course->id,
            'title' => 'Чужая группа урока',
        ]);
    }

    public function test_teacher_can_save_a_lesson_on_a_group_of_the_selected_course(): void
    {
        [$teacherUser, $course, $ownGroup] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(CreateLesson::class)
            ->fillForm($this->lessonForm($course, $ownGroup->id, 'Своя группа урока'))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('lessons', [
            'course_id' => $course->id,
            'group_id' => $ownGroup->id,
            'title' => 'Своя группа урока',
        ]);
    }

    public function test_teacher_can_save_a_lesson_with_no_group(): void
    {
        [$teacherUser, $course] = $this->teacherCourse();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(CreateLesson::class)
            ->fillForm($this->lessonForm($course, null, 'Урок без группы'))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('lessons', [
            'course_id' => $course->id,
            'group_id' => null,
            'title' => 'Урок без группы',
        ]);
    }

    public function test_teacher_cannot_move_a_lesson_onto_a_foreign_group(): void
    {
        [$teacherUser, $course, $ownGroup] = $this->teacherCourse();
        $foreignGroup = $this->foreignGroup();
        $lesson = Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $ownGroup->id,
            'title' => 'Урок своей группы',
            'block_number' => 1,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($teacherUser)
            ->test(EditLesson::class, ['record' => $lesson->id])
            ->fillForm(['group_id' => $foreignGroup->id])
            ->call('save')
            ->assertHasFormErrors(['group_id']);

        $this->assertSame($ownGroup->id, $lesson->fresh()->group_id);
    }

    public function test_admin_cannot_save_a_lesson_on_a_group_from_another_course(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        [, $course] = $this->teacherCourse();
        $foreignGroup = $this->foreignGroup();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(CreateLesson::class)
            ->fillForm($this->lessonForm($course, $foreignGroup->id, 'Админ чужая группа'))
            ->call('create')
            ->assertHasFormErrors(['group_id']);

        $this->assertDatabaseMissing('lessons', [
            'course_id' => $course->id,
            'title' => 'Админ чужая группа',
        ]);
    }

    /**
     * @return array{0: User, 1: Course, 2: Group}
     */
    private function teacherCourse(): array
    {
        $teacher = Teacher::factory()->create();
        $teacherUser = User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        CourseBlock::create(['course_id' => $course->id, 'number' => 1, 'is_active' => true]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        return [$teacherUser, $course, $group];
    }

    private function foreignGroup(): Group
    {
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        return $group;
    }

    /**
     * @return array<string, mixed>
     */
    private function lessonForm(Course $course, ?int $groupId, string $title): array
    {
        return [
            'course_id' => $course->id,
            'group_id' => $groupId,
            'title' => $title,
            'block_number' => 1,
            'lesson_date' => '2026-12-01 10:00:00',
            'is_free' => true,
        ];
    }
}
