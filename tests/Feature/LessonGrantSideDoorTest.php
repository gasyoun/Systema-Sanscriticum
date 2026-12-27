<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\PranaTransaction;
use App\Models\Tariff;
use App\Models\User;
use App\Support\BuhlerLessonPages;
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

        $this->assertSame(
            'Заметка по гранту',
            $student->lessonProgress()->where('lesson_id', $lesson->id)->first()?->pivot?->notes,
        );

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'draft',
                'body' => 'Черновик по гранту',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('homework_comments', [
            'body' => 'Черновик по гранту',
        ]);
    }

    public function test_granted_foreign_lesson_does_not_award_the_course_bonus_early(): void
    {
        config()->set('prana.enabled', true);
        $course = Course::factory()->create(['is_active' => true]);
        $own = Group::create(['name' => 'Свой поток']);
        $other = Group::create(['name' => 'Чужой поток']);
        $course->groups()->attach([$own->id, $other->id]);
        $ownLesson = Lesson::factory()->for($course)->create([
            'group_id' => $own->id,
            'is_free' => false,
            'block_number' => 1,
        ]);
        $foreign = Lesson::factory()->for($course)->create([
            'group_id' => $other->id,
            'is_free' => false,
            'block_number' => 1,
        ]);
        $student = User::factory()->create();
        $student->groups()->attach($own->id);
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'tariff' => 'block_1',
            'status' => 'paid',
        ]);
        $student->groups()->detach($other->id);
        LessonAccessGrant::query()->create([
            'user_id' => $student->id,
            'lesson_id' => $foreign->id,
            'course_id' => $course->id,
            'reason' => 'trial',
        ]);

        $this->actingAs($student)
            ->post(route('student.lesson.complete', [$course->slug, $foreign->id]))
            ->assertRedirect();

        $this->assertSame(0, PranaTransaction::query()
            ->where('user_id', $student->id)
            ->where('reason', 'course_complete')
            ->count());

        $this->actingAs($student)
            ->post(route('student.lesson.complete', [$course->slug, $ownLesson->id]))
            ->assertRedirect();

        $this->assertSame(1, PranaTransaction::query()
            ->where('user_id', $student->id)
            ->where('reason', 'course_complete')
            ->count());
    }

    public function test_grant_does_not_open_homework_on_a_members_only_lesson(): void
    {
        $course = Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG,
            'is_active' => true,
        ]);
        $group = Group::create(['name' => 'Бюлер']);
        $course->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($course)->create([
            'group_id' => $group->id,
            'title' => 'Урок XXX — Инфинитив и причастие долженствования',
            'homework_enabled' => true,
        ]);
        $student = User::factory()->create();
        LessonAccessGrant::query()->create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'course_id' => $course->id,
            'reason' => 'trial',
        ]);

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Сдача без членства',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('homework_submissions', [
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
        ]);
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
