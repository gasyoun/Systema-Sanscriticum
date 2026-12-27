<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendTelegramChatMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Services\Schedule\WeeklyFinishReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WeeklyFinishGroupHeldCountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2030-07-12 12:00', 'Europe/Moscow'));
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function runningGroup(Course $course, string $name, int $pastSessions = 1): Group
    {
        $group = Group::factory()->create(['name' => $name]);
        $course->groups()->attach($group);
        foreach (array_merge(range(-$pastSessions, -1), [1]) as $days) {
            Schedule::create([
                'group_id' => $group->id, 'course_id' => $course->id,
                'start' => now()->addDays($days), 'title' => 'Scheduled class',
            ]);
        }

        return $group;
    }

    private function lesson(Course $course, ?Group $group, string $title, int $days = -2): void
    {
        Lesson::factory()->create([
            'course_id' => $course->id, 'group_id' => $group?->id,
            'title' => $title, 'lesson_date' => now()->addDays($days),
        ]);
    }

    public function test_weekly_preview_uses_each_groups_own_and_shared_lesson_numbers(): void
    {
        config(['features.weekly_finish_report' => true]);
        $course = Course::factory()->create(['title' => 'Synthetic course', 'is_active' => true, 'is_visible' => true]);
        $am = $this->runningGroup($course, 'Morning');
        $pm = $this->runningGroup($course, 'Evening');
        $this->runningGroup($course, 'Weekend');
        $this->lesson($course, null, 'Shared #2');
        $this->lesson($course, $am, 'Practice #4');
        $this->lesson($course, $pm, 'Practice #12');
        $this->lesson($course, $am, 'Planned #90', days: 7);

        $this->assertSame(0, Artisan::call('care:weekly-finish', ['--dry-run' => true]));
        $preview = Artisan::output();
        foreach (['Morning' => 4, 'Evening' => 12, 'Weekend' => 2] as $group => $held) {
            $this->assertStringContainsString($group.'</b> (прошло '.$held.' · впереди 1)', $preview);
        }
        Queue::assertNotPushed(SendTelegramChatMessageJob::class);
    }

    public function test_count_and_schedule_fallbacks_ignore_other_groups_lesson_records(): void
    {
        $course = Course::factory()->create(['title' => 'Synthetic course', 'is_active' => true, 'is_visible' => true]);
        $am = $this->runningGroup($course, 'Morning');
        $pm = $this->runningGroup($course, 'Evening');
        $weekend = $this->runningGroup($course, 'Weekend', pastSessions: 3);
        $this->lesson($course, $am, 'Reading');
        $this->lesson($course, $am, 'Conversation');
        $this->lesson($course, $pm, 'Practice #12');

        $rows = collect(WeeklyFinishReport::build())->keyBy(fn (array $row): int => $row['group']->id);
        $this->assertSame(2, $rows[$am->id]['pastCount']);
        $this->assertSame(12, $rows[$pm->id]['pastCount']);
        $this->assertSame(3, $rows[$weekend->id]['pastCount']);
    }
}
