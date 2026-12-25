<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleAttendanceNotice;
use App\Models\User;
use App\Services\AttendanceNoticeService;
use App\Services\Bot\StudentSelfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AttendanceNoticeGroupScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.attendance_notices', true);
    }

    /**
     * @return array{course: Course, groupA: Group, groupB: Group, studentB: User, lessonA: Schedule, ownLesson: Schedule, shared: Schedule}
     */
    private function twoGroupsOfOneCourse(): array
    {
        $course = Course::factory()->create(['title' => 'Общий курс']);
        $groupA = Group::factory()->create(['name' => 'Группа А']);
        $groupB = Group::factory()->create(['name' => 'Группа Б']);
        $course->groups()->attach([$groupA->id, $groupB->id]);

        $studentB = User::factory()->create();
        $groupB->users()->attach($studentB->id);

        $lessonA = Schedule::create([
            'title' => 'Занятие группы А',
            'course_id' => $course->id,
            'group_id' => $groupA->id,
            'start' => now()->addHours(2),
            'end' => now()->addHours(4),
        ]);
        $ownLesson = Schedule::create([
            'title' => 'Занятие группы Б',
            'course_id' => $course->id,
            'group_id' => $groupB->id,
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHours(2),
        ]);
        $shared = Schedule::create([
            'title' => 'Общее занятие курса',
            'course_id' => $course->id,
            'group_id' => null,
            'start' => now()->addDays(2),
            'end' => now()->addDays(2)->addHours(2),
        ]);

        return compact('course', 'groupA', 'groupB', 'studentB', 'lessonA', 'ownLesson', 'shared');
    }

    #[Test]
    public function student_cannot_notice_another_groups_lesson_of_the_same_course(): void
    {
        ['studentB' => $studentB, 'lessonA' => $lessonA] = $this->twoGroupsOfOneCourse();

        $this->actingAs($studentB)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertDontSee('Занятие группы А');

        $this->actingAs($studentB)
            ->post(route('student.calendar.notice.store', $lessonA), [
                'status' => ScheduleAttendanceNotice::STATUS_ABSENT,
                'note' => 'чужая группа',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('schedule_attendance_notices', [
            'user_id' => $studentB->id,
            'schedule_id' => $lessonA->id,
        ]);
    }

    #[Test]
    public function student_cannot_clear_a_notice_on_another_groups_lesson(): void
    {
        ['studentB' => $studentB, 'lessonA' => $lessonA] = $this->twoGroupsOfOneCourse();

        ScheduleAttendanceNotice::create([
            'user_id' => $studentB->id,
            'schedule_id' => $lessonA->id,
            'status' => ScheduleAttendanceNotice::STATUS_LATE,
            'source' => ScheduleAttendanceNotice::SOURCE_CABINET,
        ]);

        $this->actingAs($studentB)
            ->delete(route('student.calendar.notice.destroy', $lessonA))
            ->assertForbidden();

        $this->assertDatabaseHas('schedule_attendance_notices', [
            'user_id' => $studentB->id,
            'schedule_id' => $lessonA->id,
        ]);
    }

    #[Test]
    public function student_can_notice_own_group_lesson_and_shared_course_lesson(): void
    {
        ['studentB' => $studentB, 'ownLesson' => $ownLesson, 'shared' => $shared] = $this->twoGroupsOfOneCourse();

        $this->actingAs($studentB)
            ->post(route('student.calendar.notice.store', $ownLesson), [
                'status' => ScheduleAttendanceNotice::STATUS_LATE,
            ])
            ->assertRedirect();

        $this->actingAs($studentB)
            ->post(route('student.calendar.notice.store', $shared), [
                'status' => ScheduleAttendanceNotice::STATUS_UNCERTAIN,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('schedule_attendance_notices', [
            'user_id' => $studentB->id,
            'schedule_id' => $ownLesson->id,
            'status' => ScheduleAttendanceNotice::STATUS_LATE,
        ]);
        $this->assertDatabaseHas('schedule_attendance_notices', [
            'user_id' => $studentB->id,
            'schedule_id' => $shared->id,
            'status' => ScheduleAttendanceNotice::STATUS_UNCERTAIN,
        ]);
    }

    #[Test]
    public function bot_notice_lands_on_the_students_own_group_lesson(): void
    {
        ['studentB' => $studentB, 'lessonA' => $lessonA, 'ownLesson' => $ownLesson] = $this->twoGroupsOfOneCourse();

        $reply = app(StudentSelfService::class)->handleAttendanceNotice(
            $studentB,
            'не смогу на занятие',
            ScheduleAttendanceNotice::SOURCE_TELEGRAM,
        );

        $this->assertTrue($reply['ok']);
        $this->assertDatabaseHas('schedule_attendance_notices', [
            'user_id' => $studentB->id,
            'schedule_id' => $ownLesson->id,
            'status' => ScheduleAttendanceNotice::STATUS_ABSENT,
        ]);
        $this->assertDatabaseMissing('schedule_attendance_notices', [
            'user_id' => $studentB->id,
            'schedule_id' => $lessonA->id,
        ]);
        $this->assertSame(
            $ownLesson->id,
            app(AttendanceNoticeService::class)->resolveUpcomingForUser($studentB)?->id,
        );
    }
}
