<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\AttendanceDashboard;
use App\Models\Course;
use App\Models\Group;
use App\Models\KanvaTiming;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\Tariff;
use App\Models\Teacher;
use App\Models\User;
use App\Models\WebinarAttendance;
use App\Services\Schedule\CanvasMoney;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_canvas_timing_rows_are_batched_without_changing_teacher_report(): void
    {
        config(['features.attendance_dashboard' => true]);
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $teacher = Teacher::create(['name' => 'Учебный преподаватель']);
        $makeCourse = function (string $title, bool $visible = true, bool $withGroup = true) use ($teacher): Course {
            $course = Course::factory()->create(['title' => $title, 'teacher_id' => $teacher->id, 'is_active' => true, 'is_visible' => $visible]);
            if ($withGroup) {
                $course->groups()->attach(Group::factory()->create()->id);
            }

            return $course;
        };
        $a = $makeCourse('Кочергина А');
        $b = $makeCourse('Кочергина Б');
        $makeCourse('Кочергина В'); // no timings
        $nonGrammar = $makeCourse('Учебная философия');
        $hidden = $makeCourse('Кочергина скрытая', visible: false);
        $ungrouped = $makeCourse('Кочергина без группы', withGroup: false);
        $one = [['start' => '00:00:00', 'label' => 'Учебный фрагмент']];
        $two = [...$one, ['start' => '00:01:00', 'label' => 'Учебный второй фрагмент']];
        foreach ([[$a, $one, 'valid'], [$b, $two, 'gaps'], [$a, $two, 'valid'], [$nonGrammar, $one, 'valid'], [$hidden, $one, 'valid'], [$ungrouped, $one, 'valid']] as [$course, $timings, $status]) {
            KanvaTiming::create(['course_id' => $course->id, 'timings' => $timings, 'valid_status' => $status]);
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]));
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $report = (new AttendanceDashboard)->canvasTimings();
            $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains(str_replace(['"', '`'], '', $sql), 'from kanva_timings'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame([
            'rows' => [
                ['course' => 'Кочергина А', 'timings' => 1, 'status' => 'valid', 'last' => null],
                ['course' => 'Кочергина А', 'timings' => 2, 'status' => 'valid', 'last' => null],
                ['course' => 'Кочергина Б', 'timings' => 2, 'status' => 'gaps', 'last' => null],
            ],
            'without' => 1,
        ], $report);
        DB::enableQueryLog();
        try {
            $this->get(AttendanceDashboard::getUrl())->assertOk()
                ->assertSeeText('Канва: таймкоды (ингестия из n8n)');
            $pageQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains(str_replace(['"', '`'], '', $sql), 'from kanva_timings'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $pageQueries);
        $this->assertCount(1, $queries);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_canvas_money_counts_a_student_in_two_groups_once(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        $course = Course::factory()->create([
            'title' => 'Кочергина тест',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $first = Group::factory()->create();
        $second = Group::factory()->create();
        $course->groups()->attach([$first->id, $second->id]);
        $student = User::factory()->create();
        $first->users()->attach($student->id);
        $second->users()->attach($student->id);
        Lesson::factory()->for($course)->create([
            'title' => 'Кочергина 5 (читка)',
            'lesson_date' => now()->subDay(),
            'is_published' => true,
        ]);
        foreach (range(1, 5) as $number) {
            Tariff::factory()->block($number)->create([
                'course_id' => $course->id,
                'price' => 1000,
            ]);
        }

        $report = (new AttendanceDashboard)->canvasMoney();
        $row = collect($report['rows'])->firstWhere('course', $course->title);

        $this->assertNotNull($row);
        $this->assertSame(1, $row['students']);
        $expected = (float) CanvasMoney::unpaidFor(
            $student, $course, (int) $row['cursor_block'], (int) $row['blocks_total']
        )['amount'];
        $this->assertGreaterThan(0.0, $expected);
        $this->assertSame(round($expected, 2), $row['unpaid']);
        $this->assertSame(round($expected, 2), $report['total']);
    }
}
