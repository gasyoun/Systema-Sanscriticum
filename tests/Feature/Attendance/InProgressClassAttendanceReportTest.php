<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Filament\Pages\AttendanceDashboard;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Models\WebinarAttendance;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class InProgressClassAttendanceReportTest extends TestCase
{
    use RefreshDatabase;

    public static function lessonEnds(): array
    {
        return [
            'explicit end after midnight' => ['2026-10-01 02:15:00', '2026-10-01 02:15:00'],
            'no end' => [null, '2026-10-01 01:30:00'],
            'legacy end before start' => ['2026-09-30 22:00:00', '2026-10-01 01:30:00'],
        ];
    }

    #[DataProvider('lessonEnds')]
    public function test_an_ongoing_lesson_is_not_a_completed_absence(?string $storedEnd, string $effectiveEnd): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['features.attendance_dashboard' => true, 'attendance.chronic_absence_threshold' => 2]);

        $end = Carbon::parse($effectiveEnd);
        $this->travelTo($end->copy()->subMinute());
        $teacher = Teacher::create(['name' => 'Учебный преподаватель']);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Учебная группа']);
        $group->courses()->attach($course);
        $absent = User::factory()->create();
        $present = User::factory()->create();
        $group->users()->attach([$absent->id, $present->id]);
        $lesson = fn (string $start, ?string $end): Schedule => Schedule::withoutEvents(fn () => Schedule::create([
            'title' => 'Учебное занятие', 'group_id' => $group->id, 'course_id' => $course->id,
            'start' => $start, 'end' => $end,
        ]));
        $previous = $lesson('2026-09-29 17:00:00', '2026-09-29 18:00:00');
        $lesson('2026-09-30 23:30:00', $storedEnd);
        WebinarAttendance::create([
            'schedule_id' => $previous->id, 'user_id' => $present->id,
            'zoom_participant_uuid' => 'synthetic-attendee', 'joined_at' => $previous->start,
        ]);
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        $page = app(AttendanceDashboard::class);

        $during = $page->report();
        $this->assertCount(0, $during['chronic']);
        $this->assertSame(2, $during['groups']->sole()['expected']);
        $this->assertSame(1, $during['groups']->sole()['attended']);
        $this->get(AttendanceDashboard::getUrl())->assertOk()->assertSee('Хронических неявок нет.');

        $this->travelTo($end->copy()->addSecond());
        $after = $page->report();
        $this->assertSame($absent->id, $after['chronic']->sole()['user']->id);
        $this->assertSame(4, $after['groups']->sole()['expected']);
        $this->assertSame(1, $after['groups']->sole()['attended']);
    }
}
