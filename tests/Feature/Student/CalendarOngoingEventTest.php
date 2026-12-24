<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * Карточка занятия в расписании кабинета должна жить до КОНЦА занятия,
 * а не исчезать в момент его начала.
 */
class CalendarOngoingEventTest extends TestCase
{
    use RefreshDatabase;

    private function studentInGroup(): array
    {
        $user = User::factory()->create();
        $group = Group::create(['name' => 'Поток А']);
        $user->groups()->attach($group->id);

        return [$user, $group];
    }

    public function test_calendar_renders_copy_control_and_a_status_for_its_result(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('student.calendar'))->assertOk();
        $page = new Crawler($response->getContent());
        $button = $page->filter('button#student-calendar-copy-link');
        $status = $page->filter('#student-calendar-copy-status[role="status"]');

        $this->assertSame('Скопировать ссылку', $button->text());
        $this->assertSame($response->viewData('feedUrl'), $button->attr('data-feed-url'));
        $this->assertCount(1, $status);
        $this->assertSame('', $status->text());
    }

    public function test_dashboard_keeps_the_current_group_event_until_the_default_end(): void
    {
        config(['features.cabinet_hybrid' => true]);
        [$user, $group] = $this->studentInGroup();
        $this->actingAs($user);
        $start = today()->setTime(15, 0);
        Schedule::create(['group_id' => $group->id, 'title' => '0', 'start' => $start, 'end' => $start->copy()->subHour()]);
        Schedule::create(['group_id' => $group->id, 'title' => 'Далее', 'start' => $start->copy()->addDay()]);

        $this->travelTo($start->copy()->addMinutes(30));
        $response = $this->get(route('student.dashboard'))->assertOk()->assertViewIs('student.hybrid.home');
        $this->assertSame('0', $response->viewData('nearestLive')['title']);
        $this->assertSame('0', $response->viewData('todayBand')['live']['title']);

        $this->travelTo($start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS)->addSecond());
        $this->assertSame('Далее', $this->get(route('student.dashboard'))->assertOk()->viewData('nearestLive')['title']);
    }

    public function test_nonpositive_duration_uses_the_default_calendar_window(): void
    {
        [$user, $group] = $this->studentInGroup();
        $this->actingAs($user);
        $start = today()->setTime(15, 0);
        foreach ([0, 60] as $minutes) {
            Schedule::create([
                'group_id' => $group->id,
                'title' => 'Практика '.$minutes,
                'start' => $start,
                'end' => $start->copy()->subMinutes($minutes),
            ]);
        }

        $this->travelTo($start->copy()->addMinutes(30));
        $response = $this->get(route('student.calendar'))->assertOk();
        $headings = (new Crawler($response->getContent()))->filterXPath('//h3[contains(@class, "line-clamp-2")]');
        $this->assertCount(2, $headings);
        $response->assertSee('17:00')->assertSee('Идет сейчас');

        $this->travelTo($start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS)->addSecond());
        $this->get(route('student.calendar'))->assertOk()->assertDontSee('Практика 0')->assertDontSee('Практика 60');
    }

    public function test_calendar_headings_fall_back_for_blank_titles_but_keep_zero(): void
    {
        [$user, $group] = $this->studentInGroup();
        $course = Course::factory()->create(['title' => 'Грамматика']);
        $group->courses()->attach($course->id);
        foreach (['', '  ', '0'] as $index => $title) {
            Schedule::create([
                'group_id' => $group->id,
                'course_id' => $index === 0 ? $course->id : null,
                'title' => $title,
                'start' => now()->addDays($index + 1),
            ]);
        }

        $response = $this->actingAs($user)->get(route('student.calendar'))->assertOk();
        $page = new Crawler($response->getContent());
        $headings = $page->filterXPath('//h3[contains(@class, "line-clamp-2")]')
            ->each(fn (Crawler $heading) => $heading->text());
        $this->assertSame(['Грамматика', 'Событие', '0'], $headings);
    }

    #[Test]
    public function ongoing_event_stays_visible_until_it_ends(): void
    {
        [$user, $group] = $this->studentInGroup();

        // (a) Идёт прямо сейчас: старт прошёл, конец впереди.
        $ongoing = Schedule::create([
            'title' => 'Идущее занятие',
            'link' => 'https://zoom.us/j/ongoing',
            'start' => now()->subMinutes(30),
            'end' => now()->addHour(),
            'group_id' => $group->id,
        ]);
        // (b) Будущее.
        Schedule::create([
            'title' => 'Будущее занятие',
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHour(),
            'group_id' => $group->id,
        ]);
        // (c) Завершённое — не показываем.
        Schedule::create([
            'title' => 'Прошедшее занятие',
            'start' => now()->subHours(3),
            'end' => now()->subHours(2),
            'group_id' => $group->id,
        ]);

        $response = $this->actingAs($user)->get(route('student.calendar'));

        // Кнопка ведёт на трекинг-редирект (учёт посещаемости), а не на сырой Zoom-URL.
        $response->assertOk()
            ->assertSee('Идущее занятие')
            ->assertSee(route('class.join', $ongoing), escape: false)
            ->assertSee('Будущее занятие')
            ->assertDontSee('Прошедшее занятие');
    }

    #[Test]
    public function event_without_end_uses_default_duration_window(): void
    {
        [$user, $group] = $this->studentInGroup();

        // Без end, стартовало 30 мин назад → ещё в окне DEFAULT_DURATION_HOURS.
        Schedule::create([
            'title' => 'Идёт без конца',
            'start' => now()->subMinutes(30),
            'group_id' => $group->id,
        ]);
        // Без end, стартовало 3 часа назад → окно вышло, скрываем.
        Schedule::create([
            'title' => 'Протухло без конца',
            'start' => now()->subHours(3),
            'group_id' => $group->id,
        ]);

        $response = $this->actingAs($user)->get(route('student.calendar'));

        $response->assertOk()
            ->assertSee('Идёт без конца')
            ->assertDontSee('Протухло без конца');
    }

    #[Test]
    public function calendar_loads_attendance_notices_when_enabled(): void
    {
        config()->set('features.attendance_notices', true);
        [$user, $group] = $this->studentInGroup();

        Schedule::create([
            'title' => 'Будущее занятие с отметкой',
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHour(),
            'group_id' => $group->id,
        ]);

        $this->actingAs($user)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertSee('Будущее занятие с отметкой');
    }
}
