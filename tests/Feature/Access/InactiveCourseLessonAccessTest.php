<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Выключенный курс (is_active=false) архивирован: страница курса уже 404.
 * Прямая ссылка на урок, стенограмма и сдача ДЗ не должны обходить этот архив.
 */
class InactiveCourseLessonAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_cannot_open_lesson_surfaces_of_an_inactive_course(): void
    {
        [$student, $course, $lesson] = $this->enrolledFreeLesson(active: false);

        $this->actingAs($student)
            ->get(route('student.course', $course->slug))
            ->assertNotFound();

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertNotFound();

        $this->actingAs($student)
            ->get(route('student.lesson.transcript', [$course->slug, $lesson->id]))
            ->assertNotFound();

        $this->actingAs($student)
            ->post(route('student.lesson.complete', [$course->slug, $lesson->id]))
            ->assertNotFound();
    }

    public function test_student_still_opens_the_same_lesson_while_the_course_is_active(): void
    {
        [$student, $course, $lesson] = $this->enrolledFreeLesson(active: true);

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk();
    }

    public function test_admin_lesson_link_follows_the_archived_course_page(): void
    {
        [, $course, $lesson] = $this->enrolledFreeLesson(active: false);
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('student.course', $course->slug))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertNotFound();
    }

    /**
     * @return array{0: User, 1: Course, 2: Lesson}
     */
    private function enrolledFreeLesson(bool $active): array
    {
        $course = Course::factory()->create([
            'is_active' => $active,
            'is_visible' => true,
        ]);
        $group = Group::create(['name' => 'Поток архива']);
        $course->groups()->attach($group->id);

        $student = User::factory()->create();
        $student->groups()->attach($group->id);

        Storage::disk('local')->put('transcripts/archive.json', '{"sentences":[]}');

        $lesson = Lesson::factory()->for($course)->free()->create([
            'title' => 'Урок архивного потока',
            'is_published' => true,
            'group_id' => $group->id,
            'transcript_file' => 'transcripts/archive.json',
        ]);

        return [$student, $course, $lesson];
    }
}
