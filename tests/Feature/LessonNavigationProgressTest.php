<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LessonNavigationProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_navigation_indexes_only_visible_completed_lessons_and_preserves_a_draft_note(): void
    {
        $course = Course::factory()->create(['is_active' => true]);
        $student = User::factory()->create();
        $current = Lesson::factory()->free()->create(['course_id' => $course->id]);
        $completed = Lesson::factory()->free()->create(['course_id' => $course->id]);
        $hiddenGroup = Group::create(['name' => 'Другой поток', 'status' => 'active']);
        $hidden = Lesson::factory()->free()->create(['course_id' => $course->id, 'group_id' => $hiddenGroup->id]);
        $other = Lesson::factory()->free()->create(['course_id' => Course::factory()->create()->id]);

        $student->lessonProgress()->attach([
            $current->id => ['is_completed' => false, 'notes' => 'Моя заметка до завершения'],
            $completed->id => ['is_completed' => true, 'notes' => null],
            $hidden->id => ['is_completed' => true, 'notes' => null],
            $other->id => ['is_completed' => true, 'notes' => null],
        ]);

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $current->id]))
            ->assertOk()
            ->assertViewHas('completedLessonIds', [$completed->id => true])
            ->assertViewHas('currentNote', 'Моя заметка до завершения')
            ->assertSee('Моя заметка до завершения');
    }

    public function test_current_lesson_opened_by_a_personal_grant_keeps_its_completion_outside_navigation(): void
    {
        $course = Course::factory()->create(['is_active' => true]);
        $student = User::factory()->create();
        $group = Group::create(['name' => 'Другой поток', 'status' => 'active']);
        $lesson = Lesson::factory()->create(['course_id' => $course->id, 'group_id' => $group->id]);
        LessonAccessGrant::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'granted_at' => now(),
        ]);
        $student->lessonProgress()->attach($lesson->id, ['is_completed' => true]);

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertViewHas('lessons', fn ($lessons) => $lessons->isEmpty())
            ->assertViewHas('completedLessonIds', [$lesson->id => true]);
    }

    public function test_guest_is_redirected_and_authenticated_teacher_can_see_own_progress(): void
    {
        $course = Course::factory()->create(['is_active' => true]);
        $lesson = Lesson::factory()->free()->create(['course_id' => $course->id]);
        $teacher = User::factory()->create(['role' => Roles::TEACHER]);
        $teacher->lessonProgress()->attach($lesson->id, ['is_completed' => true]);

        $url = route('student.lesson', [$course->slug, $lesson->id]);

        $this->get($url)->assertRedirect(route('login'));

        $this->actingAs($teacher)->get($url)->assertOk()
            ->assertViewHas('completedLessonIds', [$lesson->id => true]);
    }
}
