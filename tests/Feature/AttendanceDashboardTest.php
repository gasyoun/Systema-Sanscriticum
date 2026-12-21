<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\AttendanceDashboard;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Models\WebinarAttendance;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class AttendanceDashboardTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function page_is_hidden_when_feature_flag_is_off(): void
    {
        config(['features.attendance_dashboard' => false]);
        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $this->actingAs($admin);

        $this->assertFalse(AttendanceDashboard::canAccess());
    }

    /** @test */
    public function page_is_hidden_for_non_admin_non_teacher_even_with_flag_on(): void
    {
        config(['features.attendance_dashboard' => true]);
        $student = User::factory()->create();
        $this->actingAs($student);

        $this->assertFalse(AttendanceDashboard::canAccess());
    }

    /** @test */
    public function page_renders_report_for_admin_when_flag_is_on(): void
    {
        config(['features.attendance_dashboard' => true]);

        $group = Group::create(['name' => 'Группа Д1']);
        $student = User::factory()->create(['name' => 'Индира']);
        $group->users()->attach($student->id);

        $schedule = Schedule::create(['title' => 'Занятие', 'start' => now()->subDay(), 'group_id' => $group->id]);
        WebinarAttendance::create([
            'schedule_id' => $schedule->id, 'user_id' => $student->id,
            'zoom_participant_uuid' => 'd1', 'joined_at' => now()->subDay(), 'duration_seconds' => 1800,
        ]);

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $this->assertTrue(AttendanceDashboard::canAccess());

        Livewire::test(AttendanceDashboard::class)
            ->assertOk()
            ->assertSee('Индира')
            ->assertSee('Последние 90 дней')
            ->assertDontSee('Нет занятий за выбранный период');
    }

    public function test_week_without_expected_attendees_is_not_shown_as_zero_percent(): void
    {
        config(['features.attendance_dashboard' => true]);
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();

        $teacher = Teacher::create(['name' => 'Преподаватель фикстуры', 'email' => 'attendance-teacher@example.test']);
        $course = Course::factory()->create(['title' => 'Синтетическая фонетика', 'teacher_id' => $teacher->id]);
        $withRoster = Group::create(['name' => 'Группа с участником']);
        $withoutRoster = Group::create(['name' => 'Группа без участников']);
        foreach ([$withRoster, $withoutRoster] as $group) {
            $group->courses()->attach($course->id);
        }
        $student = User::factory()->create();
        $withRoster->users()->attach($student->id);

        $addSession = fn (Group $group, int $weeksAgo): Schedule => Schedule::create([
            'title' => 'Занятие фикстуры',
            'course_id' => $course->id,
            'group_id' => $group->id,
            'start' => now()->subWeeks($weeksAgo),
        ]);
        $attended = $addSession($withRoster, 3);
        $missed = $addSession($withRoster, 2);
        $empty = $addSession($withoutRoster, 1);
        WebinarAttendance::create([
            'schedule_id' => $attended->id,
            'user_id' => $student->id,
            'zoom_participant_uuid' => 'attended-fixture',
            'joined_at' => $attended->start,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));

        $response = $this->get(AttendanceDashboard::getUrl())->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $points = $xpath->query('//*[@title and starts-with(@title, "Неделя с ")]');
        $this->assertCount(3, $points);
        $weekLabel = fn (Schedule $schedule): string => 'Неделя с '.$schedule->start->copy()->startOfWeek()->toDateString().': ';
        foreach ([
            [2, $empty, 'нет ожидаемых участников', '—', 0],
            [1, $missed, '0% (0 из 1)', '0%', 1],
            [0, $attended, '100% (1 из 1)', '100%', 1],
        ] as [$index, $schedule, $description, $visible, $barCount]) {
            $point = $points->item($index);
            $this->assertSame($visible, $xpath->evaluate('normalize-space(./div[1])', $point));
            $this->assertSame($barCount, $xpath->query('./div[contains(@style, "height:")]', $point)->length);
            $this->assertSame('img', $point->getAttribute('role'));
            $this->assertSame($weekLabel($schedule).$description, $point->getAttribute('aria-label'));
        }
    }
}
