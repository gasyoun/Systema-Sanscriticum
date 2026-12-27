<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class PublicScheduleFeedOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_equal_public_calendar_starts_use_course_slug_then_session_id(): void
    {
        $this->travelTo(Carbon::parse('2031-02-13 12:00:00'));
        $teacher = Teacher::factory()->create(['name' => 'Синтетический преподаватель']);
        $category = Category::factory()->create(['slug' => 'fixture-feed-order']);

        $z = Course::factory()->create(['slug' => 'z-synthetic-order', 'teacher_id' => $teacher->id, 'is_visible' => true]);
        $a = Course::factory()->create(['slug' => 'a-synthetic-order', 'teacher_id' => $teacher->id, 'is_visible' => true]);
        $z->categories()->attach($category->id);
        $a->categories()->attach($category->id);

        $at = now()->addDay()->setTime(18, 0);
        foreach ([
            [$z, 'Группа З', 'Одновременное занятие З', $at],
            [$a, 'Группа А1', 'Первое занятие А', $at],
            [$a, 'Группа А2', 'Второе занятие А', $at],
            [$z, 'Ранняя группа З', 'Раннее занятие З', $at->copy()->subHour()],
        ] as [$course, $groupName, $title, $start]) {
            $group = Group::factory()->create(['name' => $groupName]);
            $group->courses()->attach($course->id);
            Schedule::create([
                'title' => $title,
                'group_id' => $group->id,
                'course_id' => $course->id,
                'start' => $start,
                'end' => $start->copy()->addHour(),
            ]);
        }

        $rows = $this->getJson('/api/public/schedule?direction=fixture-feed-order')->assertOk()->json('data');
        $this->assertSame(
            ['Раннее занятие З', 'Первое занятие А', 'Второе занятие А', 'Одновременное занятие З'],
            array_column($rows, 'title'),
        );
    }
}
