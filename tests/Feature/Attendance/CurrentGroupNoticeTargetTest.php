<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleAttendanceNotice;
use App\Models\User;
use App\Services\AttendanceNoticeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CurrentGroupNoticeTargetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-12 08:00', 'Europe/Moscow'));
        Http::preventStrayRequests();
        Queue::fake();
        config(['features.attendance_notices' => true]);
    }

    private function lesson(Course $course, ?Group $group, string $time, string $title): Schedule
    {
        return Schedule::create(['title' => $title, 'course_id' => $course->id, 'group_id' => $group?->id, 'start' => $time]);
    }

    public function test_a_transferred_student_records_a_late_notice_for_their_current_group(): void
    {
        $student = User::factory()->create();
        $former = Group::factory()->create();
        $current = Group::factory()->create();
        $former->users()->attach($student, ['left_at' => now()->subWeek()]);
        $current->users()->attach($student);
        $course = Course::factory()->create();
        $course->groups()->attach([$former->id, $current->id]);
        $this->lesson($course, $former, '2026-10-12 09:00', 'Previous timetable');
        $next = $this->lesson($course, $current, '2026-10-12 11:00', 'Current practice');

        $service = app(AttendanceNoticeService::class);
        $chosen = $service->resolveUpcomingForUser($student);
        $this->assertSame($next->id, $chosen?->id);
        $service->upsert($student, $chosen, ScheduleAttendanceNotice::STATUS_LATE);
        $this->assertDatabaseHas('schedule_attendance_notices', [
            'user_id' => $student->id, 'schedule_id' => $next->id, 'status' => ScheduleAttendanceNotice::STATUS_LATE,
        ]);
        $this->assertDatabaseCount('schedule_attendance_notices', 1);
    }

    public function test_only_an_active_membership_contributes_a_course_wide_lesson(): void
    {
        $student = User::factory()->create();
        $previous = Group::factory()->create();
        $previous->users()->attach($student, ['left_at' => now()->subWeek()]);
        $oldCourse = Course::factory()->create();
        $oldCourse->groups()->attach($previous);
        $this->lesson($oldCourse, null, '2026-10-12 09:00', 'Former course');
        $service = app(AttendanceNoticeService::class);
        $this->assertNull($service->resolveUpcomingForUser($student));
        $this->assertDatabaseCount('schedule_attendance_notices', 0);

        $current = Group::factory()->create();
        $current->users()->attach($student);
        $newCourse = Course::factory()->create();
        $newCourse->groups()->attach($current);
        $shared = $this->lesson($newCourse, null, '2026-10-12 10:00', 'Shared practice');
        $chosen = $service->resolveUpcomingForUser($student);
        $this->assertSame($shared->id, $chosen?->id);
        $service->upsert($student, $chosen, ScheduleAttendanceNotice::STATUS_LATE);
        $this->assertDatabaseCount('schedule_attendance_notices', 1);
    }

    public function test_an_explicit_current_group_is_still_preferred(): void
    {
        $student = User::factory()->create();
        $morning = Group::factory()->create();
        $evening = Group::factory()->create();
        $student->groups()->attach([$morning->id, $evening->id]);
        $course = Course::factory()->create();
        $course->groups()->attach([$morning->id, $evening->id]);
        $first = $this->lesson($course, $morning, '2026-10-12 09:00', 'Morning practice');
        $preferred = $this->lesson($course, $evening, '2026-10-12 18:00', 'Evening practice');

        $service = app(AttendanceNoticeService::class);
        $this->assertSame($first->id, $service->resolveUpcomingForUser($student)?->id);
        $this->assertSame($preferred->id, $service->resolveUpcomingForUser($student, $evening->id)?->id);
    }
}
