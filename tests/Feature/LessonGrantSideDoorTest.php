<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LessonGrantSideDoorTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_grant_lets_the_student_complete_note_and_draft_homework(): void
    {
        [$course, $lesson, $student] = $this->groupedPaidLesson();
        LessonAccessGrant::query()->create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'course_id' => $course->id,
            'reason' => 'trial',
        ]);

        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk();

        $this->actingAs($student)
            ->post(route('student.lesson.complete', [$course->slug, $lesson->id]))
            ->assertRedirect();

        $this->assertTrue($student->completedLessons()->where('lessons.id', $lesson->id)->exists());

        $this->actingAs($student)
            ->post(route('student.lesson.note', [$course->slug, $lesson->id]), ['notes' => 'Заметка по гранту'])
            ->assertRedirect();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'draft',
                'body' => 'Черновик по гранту',
            ])
            ->assertRedirect();
    }

    public function test_revoked_grant_does_not_open_completion_or_homework(): void
    {
        [$course, $lesson, $student] = $this->groupedPaidLesson();
        LessonAccessGrant::query()->create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'course_id' => $course->id,
            'reason' => 'trial',
            'revoked_at' => now(),
        ]);

        $this->actingAs($student)
            ->post(route('student.lesson.complete', [$course->slug, $lesson->id]))
            ->assertForbidden();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'draft',
                'body' => 'Чужой черновик',
            ])
            ->assertForbidden();

        $this->assertFalse($student->completedLessons()->where('lessons.id', $lesson->id)->exists());
    }

    public function test_paid_student_of_another_group_still_cannot_complete_the_lesson(): void
    {
        [$course, $lesson] = $this->groupedPaidLesson();
        $other = Group::create(['name' => 'Другой поток']);
        $course->groups()->attach($other->id);
        $student = User::factory()->create();
        $student->groups()->attach($other->id);
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'block_1',
            'status' => 'paid',
        ]);
        // Оплата записывает студента во все группы курса; куратор оставляет его в своём потоке.
        $student->groups()->detach($lesson->group_id);

        $this->actingAs($student)
            ->post(route('student.lesson.complete', [$course->slug, $lesson->id]))
            ->assertForbidden();

        $this->assertFalse($student->completedLessons()->where('lessons.id', $lesson->id)->exists());
    }

    public function test_club_member_can_complete_a_shelf_lesson_and_still_cannot_submit_homework(): void
    {
        config()->set('features.club_membership', true);
        config()->set('membership.club.course_slug', 'club');

        $clubCourse = Course::factory()->create(['slug' => 'club']);
        $shelf = Course::factory()->create(['club_included' => true, 'is_active' => true]);
        $group = Group::create(['name' => 'Полка']);
        $shelf->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($shelf)->create([
            'group_id' => $group->id,
            'is_free' => false,
            'block_number' => 1,
            'homework_enabled' => true,
        ]);
        $member = User::factory()->create();
        $tariff = Tariff::factory()->create([
            'course_id' => $clubCourse->id,
            'membership_months' => 1,
            'membership_tier' => MembershipTier::Club,
        ]);
        Payment::create([
            'user_id' => $member->id,
            'course_id' => $clubCourse->id,
            'amount' => (float) $tariff->price,
            'tariff' => $tariff->accessKey(),
            'status' => 'paid',
        ]);

        $this->actingAs($member)
            ->get(route('student.lesson', [$shelf->slug, $lesson->id]))
            ->assertOk();

        $this->actingAs($member)
            ->post(route('student.lesson.complete', [$shelf->slug, $lesson->id]))
            ->assertRedirect();

        $this->assertTrue($member->completedLessons()->where('lessons.id', $lesson->id)->exists());

        $this->actingAs($member)
            ->post(route('student.homework.store', [$shelf->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Проверьте клуб',
            ])
            ->assertForbidden();
    }

    /**
     * @return array{0: Course, 1: Lesson, 2: User}
     */
    private function groupedPaidLesson(): array
    {
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::create(['name' => 'Поток урока']);
        $course->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($course)->create([
            'group_id' => $group->id,
            'is_free' => false,
            'block_number' => 1,
            'homework_enabled' => true,
        ]);

        return [$course, $lesson, User::factory()->create()];
    }
}
