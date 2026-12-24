<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CalendarTravelTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public static function unusableHomeZones(): array
    {
        return [[''], ['Not/A_Timezone']];
    }

    #[DataProvider('unusableHomeZones')]
    public function test_dashboard_falls_back_to_moscow_for_an_unusable_home_zone_outside_travel(string $zone): void
    {
        config(['features.cabinet_hybrid' => true]);
        $this->travelTo(CarbonImmutable::parse('2031-02-27 21:00', 'Europe/Moscow'));
        $student = User::factory()->create(['timezone' => $zone]);
        $group = Group::create(['name' => 'Практика']);
        $student->groups()->attach($group);
        Schedule::create(['group_id' => $group->id, 'title' => 'Урок', 'start' => now()->addHour()]);

        $this->actingAs($student)->get(route('student.dashboard'))->assertOk()->assertSee('Сегодня, 22:00 · Практика');
        $this->actingAs($student)->get(route('student.calendar'))->assertOk()->assertSee('22:00');
        $this->assertSame($zone, $student->refresh()->timezone);
        $this->assertNull($student->effectiveTimezone());
        $this->assertFalse($student->isNonMskTimezone());

        $student->forceFill(['tz_override' => 'Asia/Kolkata', 'tz_override_until' => '2031-03-01']);
        $this->assertSame('Asia/Kolkata', $student->effectiveTimezone());
        $this->assertTrue($student->isNonMskTimezone());
    }

    public function test_calendar_uses_moscow_without_a_local_time_hint_for_an_empty_timezone(): void
    {
        $this->travelTo(CarbonImmutable::parse('2031-02-27 21:00', 'Europe/Moscow'));
        $student = User::factory()->create(['timezone' => '']);
        $group = Group::create(['name' => 'Практика']);
        $student->groups()->attach($group);
        Schedule::create(['group_id' => $group->id, 'title' => 'Урок', 'start' => now()->addHours(4)]);

        $page = $this->actingAs($student)->get(route('student.calendar'))->assertOk();
        $page->assertDontSee('Показано ваше время')->assertSee('01:00');
        $this->assertSame(['Завтра'], $page->viewData('groupedEvents')->keys()->all());
    }

    public static function openLessonStarts(): array
    {
        return [
            ['Asia/Kolkata', '00:30', '22:00', -60, '00:00 МСК · 02:30 ваше'],
            ['America/Los_Angeles', '23:30', '10:30', 0, '12:30 МСК · 01:30 ваше'],
            ['Asia/Kolkata', '00:30', '22:00', 45, '22:45 МСК · 01:15 ваше'],
            ['Asia/Kolkata', '00:30', '22:00', null, '00:00 МСК · 02:30 ваше'],
        ];
    }

    #[DataProvider('openLessonStarts')]
    public function test_open_lesson_date_matches_the_local_start(
        string $zone,
        string $time,
        string $moscowStart,
        ?int $minutes,
        string $expectedEnd,
    ): void {
        $local = CarbonImmutable::parse('2031-02-27 '.$time, $zone);
        $this->actingAs(User::factory()->create(['timezone' => $zone]));
        $start = $local->setTimezone('Europe/Moscow');
        $schedule = Schedule::create([
            'title' => '0',
            'start' => $start,
            'end' => $minutes === null ? null : $start->addMinutes($minutes),
        ]);
        $this->withViewErrors([])->view('student.partials.guest-seats', [
            'guestSeatsEnabled' => true,
            'guestSeatCatalogue' => collect([[
                'course' => new Course(['title' => 'Практика']),
                'schedule' => $schedule,
                'seats_left' => null,
            ]]),
        ])->assertSee($local->translatedFormat('d F, l'))
            ->assertSee($moscowStart.' МСК · '.$local->format('H:i').' ваше')
            ->assertSee($expectedEnd)
            ->assertSee('>0</p>', false);
    }

    public function test_dashboard_dates_the_next_lesson_in_the_travel_zone(): void
    {
        config(['features.cabinet_hybrid' => true]);
        $this->travelTo(CarbonImmutable::parse('2031-02-27 21:00', 'Europe/Moscow'));
        $student = User::factory()->create(['timezone' => 'Europe/Moscow']);
        $student->forceFill(['tz_override' => 'Asia/Kolkata', 'tz_override_until' => '2031-03-01'])->save();
        $group = Group::create(['name' => 'Практика']);
        $student->groups()->attach($group);
        Schedule::create(['group_id' => $group->id, 'title' => 'Урок', 'start' => now()->addHour()]);

        $this->actingAs($student);
        $meta = $this->get(route('student.dashboard'))->assertOk()->viewData('nearestLive')['meta'];
        $this->assertStringStartsWith('28 ', $meta);
        $this->assertStringEndsWith('22:00 МСК · 00:30 ваше · Практика', $meta);

        $this->travelTo(now()->addMinutes(40));
        $response = $this->get(route('student.dashboard'))->assertOk()->assertSee('Сегодня, 22:00 МСК · 00:30 ваше · Практика');
        $page = new Crawler($response->getContent());
        $date = $page->filterXPath('//h2[contains(., "Добро пожаловать")]/following-sibling::p[1]')->text();
        $this->assertSame(now('Asia/Kolkata')->translatedFormat('l, d F'), $date);
    }

    public static function travelZones(): array
    {
        return [
            'India, ahead of Moscow' => ['Asia/Kolkata', '21:00', '23:00'],
            'California, behind Moscow' => ['America/Los_Angeles', '10:30', '12:30'],
        ];
    }

    #[DataProvider('travelZones')]
    public function test_calendar_uses_the_travel_zone_through_the_selected_local_day(
        string $zone,
        string $moscowStart,
        string $moscowEnd,
    ): void {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => false]);

        $lastDay = CarbonImmutable::parse('2031-02-27 00:00', $zone);
        $this->travelTo($lastDay->subDays(2)->setTime(12, 0));
        $student = User::factory()->create(['timezone' => 'Europe/Moscow', 'tz_source' => 'manual']);
        $group = Group::create(['name' => 'Учебная группа']);
        $student->groups()->attach($group);

        // Один и тот же урок остаётся видим в календаре по обе стороны полуночи.
        $start = $lastDay->setTime(23, 30)->setTimezone('Europe/Moscow');
        Schedule::create([
            'group_id' => $group->id,
            'title' => 'Вечернее занятие',
            'start' => $start,
            'end' => $start->addHours(2),
        ]);

        $dashboard = $this->actingAs($student)->get(route('student.dashboard'))->assertOk();
        $form = (new Crawler($dashboard->getContent()))
            ->filterXPath('//input[@name="tz_override_until"]/ancestor::form');
        $this->post($form->attr('action'), [
            'tz_override' => $zone,
            'tz_override_until' => $lastDay->toDateString(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $travelHours = $moscowStart.' МСК · 23:30 ваше – '.$moscowEnd.' МСК · 01:30 ваше';
        foreach ([
            $lastDay->subDay()->setTime(12, 0),
            $lastDay->setTime(12, 0),
            $lastDay->endOfDay(),
        ] as $when) {
            $this->travelTo($when);
            $this->assertSame($travelHours, $this->calendarHours(), $when->toIso8601String());
        }

        $this->travelTo($lastDay->addDay());
        $this->assertSame($moscowStart.' – '.$moscowEnd, $this->calendarHours());
    }

    public function test_undated_override_and_unusable_legacy_zone_do_not_break_the_fallback(): void
    {
        $student = new User(['timezone' => 'Europe/Madrid', 'tz_override' => 'Asia/Kolkata']);
        $this->assertSame('Asia/Kolkata', $student->effectiveTimezone());

        $student->tz_override = 'Not/A_Timezone';
        $student->tz_override_until = '2031-02-27';
        $this->assertSame('Europe/Madrid', $student->effectiveTimezone());
    }

    private function calendarHours(): string
    {
        $page = $this->get(route('student.calendar'))->assertOk();
        $card = (new Crawler($page->getContent()))->filterXPath('//h3[normalize-space(.)="Вечернее занятие"]/parent::div');

        return $card->filterXPath('.//i[contains(@class, "fa-clock")]/parent::div')->text();
    }
}
