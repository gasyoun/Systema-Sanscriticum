<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Calendar\IcsFeedBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Sabre\VObject\Reader;
use Tests\TestCase;

class CalendarFeedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Фид отдаёт только НЕистёкшие занятия (IcsFeedBuilder: `end >= now()`),
     * поэтому фикстуры с абсолютными датами обязаны пиниться к фиксированному
     * «сейчас» — иначе тест зелёный до 12:00Z того же дня и красный после
     * (ровно это и случилось 10-08-2026, H2541).
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function studentInGroup(): array
    {
        $user = User::factory()->create();
        $group = Group::create(['name' => 'Поток А']);
        $user->groups()->attach($group->id);

        return [$user, $group];
    }

    /** H6347 — преподаватель: User с teacher_id + курс, который он ведёт. */
    private function teacherLedGroup(): array
    {
        $teacher = Teacher::factory()->create();
        $user = User::factory()->create(['teacher_id' => $teacher->id, 'role' => 'teacher']);
        $course = Course::factory()->create(['title' => 'Грамматика по Кочергиной', 'teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Гр.57']);
        $group->courses()->attach($course->id);

        return [$user, $group];
    }

    public function test_invalid_end_uses_default_duration_and_keeps_lesson_until_that_end(): void
    {
        [$user, $group] = $this->studentInGroup();
        $start = Carbon::parse('2026-08-11 00:30:00', 'Europe/Moscow');
        $schedule = Schedule::create([
            'title' => 'Занятие после полуночи',
            'start' => $start,
            'end' => $start->copy()->subHour(),
            'group_id' => $group->id,
        ]);

        $path = route('student.calendar.feed', [
            'user' => $user->id,
            'token' => $user->calendarFeedToken()->token,
        ]);
        $uid = 'UID:schedule-'.$schedule->id.'@';
        $expectedEnd = $start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS)->utc()->format('Ymd\THis\Z');

        $before = $this->get($path)->assertOk()->getContent();
        $this->assertStringContainsString($uid, $before);
        $this->assertStringContainsString('DTSTART:20260810T213000Z', $before);
        $this->assertStringContainsString('DTEND:'.$expectedEnd, $before);

        Carbon::setTestNow($start->copy()->addMinutes(30));
        $schedule->update(['end' => $start]);
        $ongoing = $this->get($path)->assertOk()->getContent();
        $this->assertStringContainsString($uid, $ongoing);
        $this->assertStringContainsString('DTEND:'.$expectedEnd, $ongoing);

        Carbon::setTestNow($start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS)->addSecond());
        $expired = $this->get($path)->assertOk()->getContent();
        $this->assertStringNotContainsString($uid, $expired);
    }

    public function test_single_day_course_block_preserves_local_date_across_utc_midnight(): void
    {
        [$user, $group] = $this->studentInGroup();
        $course = Course::factory()->create();
        $group->courses()->attach($course->id);
        CourseBlock::factory()->for($course)->create([
            'starts_at' => Carbon::parse('2027-01-01 00:30:00', 'Europe/Moscow'),
            'ends_at' => null,
        ]);

        $response = $this->get(route('student.calendar.feed', [
            'user' => $user->id,
            'token' => $user->calendarFeedToken()->token,
        ]))->assertOk();

        $this->assertStringContainsString("DTSTART;VALUE=DATE:20270101\r\nDTEND;VALUE=DATE:20270102", $response->getContent());
    }

    public function test_course_block_with_a_stale_end_is_a_one_day_event(): void
    {
        [$user, $group] = $this->studentInGroup();
        $course = Course::factory()->create();
        $group->courses()->attach($course->id);

        foreach (['2031-01-31', '2030-12-31'] as $index => $staleDate) {
            CourseBlock::factory()->for($course)->create([
                'number' => $index + 1,
                'starts_at' => Carbon::parse('2031-02-01 14:00:00', 'Europe/Moscow'),
                'ends_at' => Carbon::parse($staleDate.' 23:59:00', 'Europe/Moscow'),
            ]);
        }

        $calendar = Reader::read(app(IcsFeedBuilder::class)->build($user));
        $events = $calendar->select('VEVENT');
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertSame('20310201', (string) $event->DTSTART);
            $this->assertSame('20310202', (string) $event->DTEND);
        }
    }

    public function test_calendar_reader_preserves_a_folded_lesson_url_in_both_fields(): void
    {
        [$user, $group] = $this->studentInGroup();
        $url = 'https://zoom.us/j/61?lang=ru&name=A%26B&ref='.str_repeat('abc', 24);
        Schedule::create([
            'title' => 'Практика',
            'group_id' => $group->id,
            'start' => now()->addDay(),
            'zoom_join_url' => $url,
        ]);

        $ics = app(IcsFeedBuilder::class)->build($user);
        $this->assertMatchesRegularExpression('/LOCATION:[^\r\n]+\r\n /', $ics);
        $event = Reader::read($ics)->VEVENT;
        $this->assertSame($url, (string) $event->LOCATION);
        $this->assertSame('Zoom: '.$url, (string) $event->DESCRIPTION);
    }

    public function test_calendar_reader_imports_a_new_year_lesson_and_its_reminder(): void
    {
        $this->travelTo(Carbon::parse('2030-12-31 15:00', 'Europe/Moscow'));
        [$user, $group] = $this->studentInGroup();
        $start = today()->setTime(23, 30);
        $title = str_repeat('अЯ', 20).", урок; часть 1\\n\rРазбор";
        Schedule::create(['title' => $title, 'group_id' => $group->id, 'start' => $start, 'end' => $start]);

        $calendar = Reader::read(app(IcsFeedBuilder::class)->build($user));
        $this->assertCount(1, $calendar->select('VEVENT'));
        $event = $calendar->VEVENT;
        $decoded = str_replace("\r", "\n", $title);
        $this->assertSame($decoded, (string) $event->SUMMARY);
        $this->assertSame('20301231T203000Z', (string) $event->DTSTART);
        $this->assertSame('20301231T223000Z', (string) $event->DTEND);
        $localEnd = $event->DTEND->getDateTime()->setTimezone(new \DateTimeZone('Europe/Moscow'));
        $this->assertSame('2031-01-01 01:30', $localEnd->format('Y-m-d H:i'));
        $this->assertCount(1, $event->select('VALARM'));
        $this->assertSame('DISPLAY', (string) $event->VALARM->ACTION);
        $this->assertSame('-PT10M', (string) $event->VALARM->TRIGGER);
        $this->assertSame('Через 10 минут: '.$decoded, (string) $event->VALARM->DESCRIPTION);
    }

    public function test_multiline_titles_round_trip_through_utf8_folding(): void
    {
        [$user, $group] = $this->studentInGroup();
        $prefix = str_repeat('Я', 33).'अ';
        Schedule::create([
            'title' => $prefix."\rЧтение\r\nРазбор\nИтоги",
            'start' => now()->addDay(),
            'group_id' => $group->id,
        ]);

        $body = app(IcsFeedBuilder::class)->build($user);
        foreach (explode("\r\n", $body) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $unfolded = str_replace("\r\n ", '', $body);
        $this->assertContains('SUMMARY:'.$prefix.'\nЧтение\nРазбор\nИтоги', explode("\r\n", $unfolded));
    }

    #[Test]
    public function feed_returns_valid_vcalendar_with_schedule_events_in_utc(): void
    {
        [$user, $group] = $this->studentInGroup();

        // MSK — UTC+3, so 15:00 MSK must serialize as 12:00Z.
        Schedule::create([
            'title' => 'Занятие по грамматике',
            'zoom_join_url' => 'https://zoom.us/j/123456',
            'start' => Carbon::parse('2026-08-10 15:00:00', 'Europe/Moscow'),
            'end' => Carbon::parse('2026-08-10 16:00:00', 'Europe/Moscow'),
            'group_id' => $group->id,
        ]);

        $token = $user->calendarFeedToken()->token;

        $response = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/calendar; charset=utf-8');

        $body = $response->getContent();
        $this->assertStringContainsString('BEGIN:VCALENDAR', $body);
        $this->assertStringContainsString('END:VCALENDAR', $body);
        $this->assertStringContainsString('SUMMARY:Занятие по грамматике', $body);
        $this->assertStringContainsString('DTSTART:20260810T120000Z', $body);
        $this->assertStringContainsString('DTEND:20260810T130000Z', $body);
        $this->assertStringContainsString('zoom.us/j/123456', $body);
    }

    public function test_zero_titles_survive_in_event_summaries_and_alarms(): void
    {
        [$user, $group] = $this->studentInGroup();
        $course = Course::factory()->create(['title' => 'Санскрит']);
        $group->courses()->attach($course->id);
        Schedule::create(['title' => '0', 'start' => now()->addDay(), 'group_id' => $group->id]);
        CourseBlock::factory()->for($course)->withDates(now()->addDay(), now()->addDays(2))->create(['title' => '0']);

        $response = $this->get(route('student.calendar.feed', [
            'user' => $user->id,
            'token' => $user->calendarFeedToken()->token,
        ]))->assertOk();
        $lines = explode("\r\n", $response->getContent());
        $this->assertContains('SUMMARY:0', $lines);
        $this->assertContains('DESCRIPTION:Через 10 минут: 0', $lines);
        $this->assertContains('SUMMARY:Санскрит — 0', $lines);
        $this->assertContains('DESCRIPTION:Санскрит — 0', $lines);
    }

    #[Test]
    public function feed_includes_course_block_date_ranges_as_all_day_events(): void
    {
        [$user, $group] = $this->studentInGroup();
        $course = Course::factory()->create(['title' => 'Санскрит для начинающих']);
        $group->courses()->attach($course->id);

        CourseBlock::factory()->for($course)->withDates(
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-30')
        )->create(['title' => 'Блок 1']);

        $token = $user->calendarFeedToken()->token;

        $response = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]));

        $response->assertOk();
        $body = $response->getContent();
        $this->assertStringContainsString('DTSTART;VALUE=DATE:20260901', $body);
        // DTEND is exclusive: day AFTER the block's last day.
        $this->assertStringContainsString('DTEND;VALUE=DATE:20261001', $body);
        $this->assertStringContainsString('Санскрит для начинающих', $body);
    }

    #[Test]
    public function revoked_token_returns_404(): void
    {
        [$user] = $this->studentInGroup();
        $feedToken = $user->calendarFeedToken();
        $feedToken->update(['revoked_at' => now()]);

        $response = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $feedToken->token]));

        $response->assertNotFound();
    }

    #[Test]
    public function wrong_token_returns_404(): void
    {
        [$user] = $this->studentInGroup();
        $user->calendarFeedToken();

        $response = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => 'not-the-real-token']));

        $response->assertNotFound();
    }

    #[Test]
    public function regenerate_revokes_old_token_and_issues_a_new_one(): void
    {
        [$user] = $this->studentInGroup();
        $oldToken = $user->calendarFeedToken()->token;

        $this->actingAs($user)
            ->post(route('student.calendar.feed.regenerate'))
            ->assertRedirect();

        $newToken = $user->fresh()->calendarFeedToken()->token;

        $this->assertNotEquals($oldToken, $newToken);

        $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $oldToken]))
            ->assertNotFound();

        $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $newToken]))
            ->assertOk();
    }

    // ==========================================
    // H6347 — преподавательский фид + VALARM + токен для teacher/admin
    // ==========================================

    #[Test]
    public function feed_includes_schedules_of_groups_where_user_teaches(): void
    {
        [$user, $group] = $this->teacherLedGroup();

        // Канарейка-форма: суббота 09:00 МСК = 06:00Z (решение MG TEACHER-ALARM-T10).
        $saturday = Carbon::parse('2026-10-17 09:00:00', 'Europe/Moscow');
        Schedule::create([
            'title' => 'Грамматика по Кочергиной гр.57',
            'start' => $saturday,
            'end' => $saturday->copy()->addHours(2),
            'group_id' => $group->id,
        ]);

        $token = $user->calendarFeedToken()->token;

        $response = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]));

        $response->assertOk();
        $body = $response->getContent();
        // У преподавателя НЕТ студенческих членств user->groups — событие пришло
        // именно через courses.teacher_id (группа, где он преподаёт).
        $this->assertStringContainsString('SUMMARY:Грамматика по Кочергиной гр.57', $body);
        $this->assertStringContainsString('DTSTART:20261017T060000Z', $body);
    }

    #[Test]
    public function student_feed_does_not_gain_foreign_teacher_groups(): void
    {
        // Регресс-сторож: расширение под преподавателей не должно раздать
        // студенту чужие группы, которых нет в его user->groups.
        [$student] = $this->studentInGroup();
        [, $foreignGroup] = $this->teacherLedGroup();

        Schedule::create([
            'title' => 'Чужое занятие',
            'start' => Carbon::parse('2026-10-17 09:00:00', 'Europe/Moscow'),
            'end' => Carbon::parse('2026-10-17 11:00:00', 'Europe/Moscow'),
            'group_id' => $foreignGroup->id,
        ]);

        $token = $student->calendarFeedToken()->token;

        $body = $this->get(route('student.calendar.feed', ['user' => $student->id, 'token' => $token]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Чужое занятие', $body);
    }

    #[Test]
    public function every_vevent_carries_valarm_minus_pt10m(): void
    {
        [$user, $group] = $this->studentInGroup();
        $course = Course::factory()->create();
        $group->courses()->attach($course->id);
        CourseBlock::factory()->for($course)->withDates(
            Carbon::parse('2026-09-01'),
            Carbon::parse('2026-09-05')
        )->create(['title' => 'Блок 1']);

        Schedule::create([
            'title' => 'Занятие по грамматике',
            'start' => Carbon::parse('2026-08-10 15:00:00', 'Europe/Moscow'),
            'end' => Carbon::parse('2026-08-10 16:00:00', 'Europe/Moscow'),
            'group_id' => $group->id,
        ]);

        $token = $user->calendarFeedToken()->token;
        $body = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]))
            ->assertOk()
            ->getContent();

        // Каждый VEVENT (и timed schedule, и all-day course block) несёт VALARM.
        $this->assertSame(
            substr_count($body, 'BEGIN:VEVENT'),
            substr_count($body, 'BEGIN:VALARM'),
            'Every VEVENT must carry a VALARM component'
        );
        $this->assertStringContainsString('TRIGGER:'.IcsFeedBuilder::VALARM_TRIGGER, $body);
    }

    #[Test]
    public function teacher_calendar_page_issues_feed_token_for_teacher_user(): void
    {
        [$user, $group] = $this->teacherLedGroup();

        $response = $this->actingAs($user)->get(route('teacher.calendar'));

        $response->assertOk();
        $response->assertSee('webcal://');

        // Токен со страницы реально открывает фид с преподавательскими событиями.
        $token = $user->fresh()->calendarFeedToken()->token;
        $body = $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $token]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('BEGIN:VCALENDAR', $body);
    }

    #[Test]
    public function teacher_calendar_page_serves_admin_and_redirects_plain_students(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('teacher.calendar'))->assertOk();

        $plainStudent = User::factory()->create(['role' => 'student']);

        $this->actingAs($plainStudent)
            ->get(route('teacher.calendar'))
            ->assertRedirect(route('student.calendar'));
    }

    #[Test]
    public function teacher_calendar_regenerate_route_revokes_old_token(): void
    {
        [$user] = $this->teacherLedGroup();
        $oldToken = $user->calendarFeedToken()->token;

        $this->actingAs($user)
            ->post(route('teacher.calendar.feed.regenerate'))
            ->assertRedirect();

        $newToken = $user->fresh()->calendarFeedToken()->token;
        $this->assertNotEquals($oldToken, $newToken);

        $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $oldToken]))
            ->assertNotFound();

        $this->get(route('student.calendar.feed', ['user' => $user->id, 'token' => $newToken]))
            ->assertOk();
    }
}
