<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class PublicScheduleSummaryOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_uses_upcoming_overview_as_nearest_but_keeps_numbering(): void
    {
        config(['features.schedule_full_post' => true]);
        $this->travelTo(Carbon::parse('2027-02-20 12:00:00', 'Europe/Moscow'));

        $course = Course::factory()->create([
            'title' => 'Курс с обзорным занятием',
            'slug' => 'overview-summary',
            'is_active' => true,
            'is_visible' => true,
        ]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        Schedule::create([
            'title' => 'Обзорное занятие',
            'course_id' => $course->id,
            'group_id' => $group->id,
            'start' => Carbon::parse('2027-03-01 19:00:00', 'Europe/Moscow'),
            'is_overview' => true,
        ]);
        Schedule::create([
            'title' => 'Первое занятие',
            'course_id' => $course->id,
            'group_id' => $group->id,
            'start' => Carbon::parse('2027-03-10 11:00:00', 'Europe/Moscow'),
        ]);

        $this->get('/raspisanie')
            ->assertOk()
            ->assertSee('пн 19:00')
            ->assertDontSee('ср 11:00')
            ->assertSee('Обзорное занятие (не в счет 1)')
            ->assertSee('1-е занятие')
            ->assertSee('сейчас 1-е');
    }
}
