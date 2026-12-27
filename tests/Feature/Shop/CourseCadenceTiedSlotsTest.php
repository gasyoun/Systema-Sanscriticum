<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\Schedule;
use App\Support\CourseCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CourseCadenceTiedSlotsTest extends TestCase
{
    use RefreshDatabase;

    public function test_equal_start_times_have_the_same_stable_next_session_in_a_single_and_batch_lookup(): void
    {
        [$course, $empty] = Course::factory()->live()->count(2)->create();
        $now = Carbon::parse('2031-02-13 12:00:00');

        Schedule::create([
            'title' => 'Предыдущее синтетическое занятие',
            'course_id' => $course->id,
            'start' => $now->copy()->subWeek()->subHour(),
            'end' => $now->copy()->subWeek(),
        ]);

        $slot = [
            'course_id' => $course->id,
            'start' => $now->copy()->subHour(),
            'end' => $now->copy(),
        ];
        $regular = Schedule::create($slot + ['title' => 'Синтетическое занятие']);
        Schedule::create($slot + ['title' => 'Синтетическое обзорное занятие', 'is_overview' => true]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $single = CourseCadence::for($course, $now);
            $batch = CourseCadence::forMany(collect([$course, $empty]), $now);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        foreach ([$single, $batch[$course->id]] as $cadence) {
            $this->assertSame($regular->id, $cadence->next()?->id);
            $this->assertSame(2, $cadence->total());
            $this->assertSame(1, $cadence->past());
            $this->assertSame(1, $cadence->remaining());
        }
        $this->assertNull($batch[$empty->id]->next());

        // Some databases happen to return matching rows in ID order even when
        // the secondary sort is missing. Require the explicit tie-breaker.
        $scheduleQueries = collect($queries)->pluck('query')
            ->map(fn (string $sql): string => str_replace(['"', '`'], '', strtolower($sql)))
            ->filter(fn (string $sql): bool => str_contains($sql, 'from schedules '));
        $this->assertCount(2, $scheduleQueries);
        foreach ($scheduleQueries as $sql) {
            $this->assertStringContainsString('order by start asc, id asc', $sql);
        }
    }
}
