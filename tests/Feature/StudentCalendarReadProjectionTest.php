<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\FeedToken;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\ScheduleAttendanceNotice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StudentCalendarReadProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_renders_cards_without_hydrating_unused_course_and_group_fields(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        $this->travelTo(CarbonImmutable::parse('2031-02-27 21:00', 'Europe/Moscow'));
        config(['features.attendance_notices' => true]);

        $student = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        // Invented fixture value for the existing feed record. Never open the feed.
        FeedToken::create(['user_id' => $student->id, 'token' => str_repeat('z', 48)]);
        $own = Group::factory()->create(['name' => 'Синтетическая группа']);
        $foreign = Group::factory()->create(['name' => 'Другая синтетическая группа']);
        $student->groups()->attach($own->id);

        $courses = collect();
        $schedules = collect();
        foreach (range(1, 12) as $number) {
            $course = Course::factory()->create([
                'title' => sprintf('Курс календаря %02d', $number),
                'slug' => sprintf('calendar-fixture-%02d', $number),
                'description' => str_repeat('synthetic description ', 500),
                'teacher_notes' => str_repeat('synthetic notes ', 500),
                'audience' => str_repeat('synthetic audience ', 500),
            ]);
            $course->groups()->attach($own->id);
            $courses->push($course);
            $schedules->push(Schedule::create([
                'course_id' => $course->id,
                'group_id' => $own->id,
                'title' => $number === 1 ? '' : sprintf('Карточка %02d', $number),
                'start' => $number === 1 ? now()->subMinutes(30) : now()->addDays($number - 1),
                'end' => $number === 1 ? now()->addHour() : null,
                'description' => $number === 1 ? 'Синтетическое описание https://example.invalid/session' : null,
            ]));
        }

        $guestCourse = Course::factory()->create([
            'title' => 'Гостевой курс',
            'slug' => 'calendar-fixture-guest',
            'description' => str_repeat('synthetic description ', 500),
        ]);
        $guestCourse->groups()->attach($foreign->id);
        $guest = Schedule::create([
            'course_id' => $guestCourse->id,
            'group_id' => $foreign->id,
            'title' => 'Гостевая карточка',
            'start' => now()->addHours(2),
        ]);
        ScheduleAccessGrant::create([
            'user_id' => $student->id,
            'schedule_id' => $guest->id,
            'course_id' => $guestCourse->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'granted_at' => now(),
        ]);
        ScheduleAttendanceNotice::create([
            'user_id' => $student->id,
            'schedule_id' => $schedules[0]->id,
            'status' => ScheduleAttendanceNotice::STATUS_LATE,
            'source' => ScheduleAttendanceNotice::SOURCE_CABINET,
        ]);

        Schedule::create(['title' => 'Другая карточка', 'group_id' => $foreign->id, 'start' => now()->addHour()]);
        Schedule::create(['title' => 'Прошедшая карточка', 'group_id' => $own->id, 'start' => now()->subHours(Schedule::DEFAULT_DURATION_HOURS + 1)]);
        $global = Schedule::create(['title' => '0', 'start' => now()->addHours(3)]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->actingAs($student)->get(route('student.calendar'))
            ->assertOk()
            ->assertSee('Показано ваше время (Asia/Kolkata)')
            ->assertSee('20:30 МСК · 23:00 ваше')
            ->assertSee('Идет сейчас')
            ->assertSee('Синтетическое описание')
            ->assertSee(route('class.join', $schedules[0]), escape: false)
            ->assertSee('Гостевое место')
            ->assertSee('Освободить место')
            ->assertSee('Опоздает')
            ->assertDontSee('Другая карточка')
            ->assertDontSee('Прошедшая карточка');
        $headings = (new Crawler($response->getContent()))
            ->filterXPath('//h3[contains(@class, "line-clamp-2")]')
            ->each(fn (Crawler $heading): string => $heading->text());
        $this->assertSame([$courses[0]->title, 'Гостевая карточка', '0', ...$schedules->slice(1)->pluck('title')->all()], $headings);
        foreach ($courses->concat([$guestCourse]) as $course) {
            $response->assertSee(route('student.course', $course->slug), escape: false);
        }
        $rows = $response->viewData('groupedEvents')->flatten(1);
        $this->assertSame([$schedules[0]->id, $guest->id, $global->id, ...$schedules->slice(1)->pluck('id')->all()], $rows->pluck('id')->all());
        $this->assertSame([$guest->id], $response->viewData('guestSeats')->keys()->all());
        $this->assertSame([$schedules[0]->id], $response->viewData('myNotices')->keys()->all());
        $firstQueries = DB::getQueryLog();

        DB::flushQueryLog();
        config(['features.attendance_notices' => false]);
        $disabled = $this->get(route('student.calendar'))
            ->assertOk()
            ->assertSee('Гостевое место')
            ->assertDontSee('Если не сможете быть как обычно');
        $this->assertSame($rows->pluck('id')->all(), $disabled->viewData('groupedEvents')->flatten(1)->pluck('id')->all());
        $this->assertTrue($disabled->viewData('myNotices')->isEmpty());
        $secondQueries = DB::getQueryLog();

        DB::flushQueryLog();
        $this->travel(40)->days();
        $empty = $this->get(route('student.calendar'))->assertOk()->assertDontSee('Гостевая карточка');
        $this->assertTrue($empty->viewData('groupedEvents')->isEmpty());
        $emptyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach (array_merge($firstQueries, $secondQueries, $emptyQueries) as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
        }

        foreach ([$rows, $disabled->viewData('groupedEvents')->flatten(1)] as $visibleRows) {
            foreach ($visibleRows as $event) {
                $this->assertFalse($event->relationLoaded('group'));
                $this->assertTrue($event->relationLoaded('course'));
                if ($event->course !== null) {
                    $this->assertSame(['id', 'title', 'slug'], array_keys($event->course->getAttributes()));
                }
            }
        }
    }
}
