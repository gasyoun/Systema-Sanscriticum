<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicWidgetPageTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/widgets/schedule';

    public function test_widget_page_is_public_and_renders_filter_controls(): void
    {
        $response = $this->get(self::URL);

        $response->assertOk();
        // Контролы фильтрации присутствуют в серверном HTML (опции наполняет JS).
        $response->assertSee('Все направления');
        $response->assertSee('Все преподаватели');
        $response->assertSee('sw-filter-direction');
        $response->assertSee('sw-filter-teacher');
        $response->assertSee('sw-schedule');
    }

    public function test_widget_scopes_frame_ancestors_to_samskrtam_only(): void
    {
        $response = $this->get(self::URL);

        $response->assertOk();

        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($csp, 'Виджет должен отдавать заголовок Content-Security-Policy.');
        $this->assertStringContainsString('frame-ancestors', $csp);
        $this->assertStringContainsString('samskrtam.ru', $csp);
        // X-Frame-Options не выставляем — он не умеет несколько origin и конфликтует с CSP.
        $this->assertNull($response->headers->get('X-Frame-Options'));
    }

    public function test_full_schedule_widget_keeps_group_only_and_running_courses_until_effective_end(): void
    {
        config(['features.schedule_full_post' => true]);
        $this->travelTo(now()->startOfHour());

        $future = Course::factory()->create(['title' => 'A — прямое будущее']);
        $groupOnly = Course::factory()->create(['title' => 'B — будущая группа']);
        $explicit = Course::factory()->create(['title' => 'C — идёт до явного конца']);
        $inferred = Course::factory()->create(['title' => 'D — идёт до расчётного конца']);
        $past = Course::factory()->create(['title' => 'E — прошедшая группа']);
        $hidden = Course::factory()->hidden()->create(['title' => 'F — скрытая группа']);
        $inactive = Course::factory()->create(['title' => 'G — неактивный курс', 'is_active' => false]);

        Schedule::create(['title' => 'Занятие', 'course_id' => $future->id, 'start' => now()->addDay()]);
        Schedule::create(['title' => 'Занятие', 'course_id' => $explicit->id, 'start' => now()->subMinutes(30), 'end' => now()->addMinutes(30)]);
        Schedule::create(['title' => 'Занятие', 'course_id' => $inactive->id, 'start' => now()->addDay()]);

        foreach ([
            [$groupOnly, now()->addDay()],
            [$inferred, now()->subMinutes(30)],
            [$past, now()->subHours(Schedule::DEFAULT_DURATION_HOURS + 1)],
            [$hidden, now()->addDay()],
        ] as [$course, $start]) {
            $group = Group::factory()->create();
            $course->groups()->attach($group->id);
            Schedule::create(['title' => 'Занятие', 'group_id' => $group->id, 'start' => $start]);
        }

        $response = $this->get(self::URL)
            ->assertOk()
            ->assertSee('Полные расписания курсов')
            ->assertSeeInOrder([$future->title, $groupOnly->title, $explicit->title, $inferred->title])
            ->assertDontSee($past->title)
            ->assertDontSee($hidden->title)
            ->assertDontSee($inactive->title);
        $this->assertSame(4, substr_count($response->getContent(), 'data-msk-timestamp="'));

        $this->travel(Schedule::DEFAULT_DURATION_HOURS)->hours();
        $this->get(self::URL)
            ->assertOk()
            ->assertSee($future->title)
            ->assertSee($groupOnly->title)
            ->assertDontSee($explicit->title)
            ->assertDontSee($inferred->title);

        config(['features.schedule_full_post' => false]);
        $this->get(self::URL)->assertOk()->assertDontSee('Полные расписания курсов');
    }
}
