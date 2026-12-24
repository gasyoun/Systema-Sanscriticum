<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Recordings\RecordingGapFinder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RecordingGapFinderBatchReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_course_date_slots_share_checks_without_changing_gap_payload(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $oldTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            config([
                'app.timezone' => 'Europe/Moscow',
                'recording_gap.skip_title_substrings' => ['fixture skip'],
                'recording_gap.skip_course_ids' => [],
            ]);

            $courses = [];
            foreach (range('A', 'H') as $label) {
                $courses[$label] = DB::table('courses')->insertGetId([
                    'title' => 'Fixture '.$label, 'slug' => 'fixture-'.strtolower($label),
                    'format' => 'live', 'is_visible' => true, 'is_active' => true,
                ]);
            }
            config(['recording_gap.skip_course_ids' => [$courses['H']]]);

            $groups = [];
            foreach (range(1, 4) as $n) {
                $groups[$n] = DB::table('groups')->insertGetId([
                    'name' => 'Fixture group '.$n, 'slug' => 'fixture-group-'.$n, 'telegram_chat_id' => (string) $n,
                ]);
            }
            $groups[0] = DB::table('groups')->insertGetId([
                'name' => 'No chat', 'slug' => 'fixture-no-chat', 'telegram_chat_id' => null,
            ]);

            $lesson = fn (string $course, string $date, array $fields = []) => DB::table('lessons')->insert(array_replace([
                'course_id' => $courses[$course], 'title' => 'Fixture lesson', 'lesson_date' => $date,
                'is_published' => true, 'block_number' => 1, 'is_free' => false,
            ], $fields));
            $lesson('A', '2030-01-03', ['rutube_url' => 'https://example.invalid/fixture']);
            $lesson('B', '2030-01-03', ['recording_attached_at' => '2030-01-03 00:01:00']);
            $lesson('C', '2030-01-03', ['rutube_url' => " \t "]);
            $lesson('D', '2030-01-03', [
                'is_published' => false, 'video_url' => 'https://example.invalid/unpublished',
                'recording_attached_at' => '2030-01-03 00:01:00',
            ]);

            $base = CarbonImmutable::parse('2030-01-02 21:00:00', 'UTC');
            $expected = [];
            $withoutChat = [];
            $slot = function (string $course, int $group, CarbonImmutable $start, ?string $reason, string $title = 'Fixture slot') use ($courses, $groups, &$expected, &$withoutChat): void {
                $id = DB::table('schedules')->insertGetId([
                    'title' => $title, 'course_id' => $courses[$course], 'group_id' => $groups[$group],
                    'start' => $start->toDateTimeString(),
                ]);
                if ($reason === null) {
                    return;
                }
                $payload = [
                    'schedule_id' => $id,
                    'lesson_date' => $start->timezone('Europe/Moscow')->toDateString(),
                    'start' => $start->timezone('Europe/Moscow')->format('Y-m-d H:i'),
                    'course_id' => $courses[$course],
                    'course' => 'Fixture '.$course,
                    'group_id' => $groups[$group],
                    'group' => $group === 0 ? 'No chat' : 'Fixture group '.$group,
                    'chat_id' => $group === 0 ? '' : (string) $group,
                    'reason' => $reason,
                ];
                if ($group === 0) {
                    $withoutChat[] = $payload;
                } else {
                    $expected[] = $payload;
                }
            };
            foreach ([
                ['A', null], ['B', null], ['C', 'no-recording'], ['D', 'no-recording'],
                ['E', 'no-lesson'], ['A', 'no-lesson'],
            ] as $i => [$course, $reason]) {
                $day = $i === 5 ? $base->addDay() : $base;
                foreach (range(1, 4) as $group) {
                    $slot($course, $group, $day->addMinutes($i * 4 + $group), $reason);
                }
            }
            $slot('C', 0, $base->addMinutes(30), 'no-recording');
            $slot('F', 0, $base->addMinutes(31), 'no-lesson');
            $slot('G', 1, $base->addMinutes(32), null, 'FIXTURE SKIP title');
            $slot('H', 1, $base->addMinutes(33), null);

            $finder = new RecordingGapFinder;
            $run = function (bool $include) use ($finder, $base): array {
                DB::flushQueryLog();
                DB::enableQueryLog();
                try {
                    $result = $finder->gaps($base->subMinute(), $base->addDays(2), $include);
                    $queries = DB::getQueryLog();
                } finally {
                    DB::disableQueryLog();
                    DB::flushQueryLog();
                }
                $lessonReads = 0;
                foreach ($queries as $query) {
                    $this->assertStringStartsWith('select', strtolower(ltrim($query['query'])));
                    if (preg_match('/\bfrom\s+["`]?lessons["`]?(?:\s|$)/i', $query['query'])) {
                        $lessonReads++;
                    }
                }

                return [$result, $lessonReads];
            };
            [$result, $reads] = $run(false);
            $this->assertSame($expected, $result);
            $this->assertCount(16, $result);
            $this->assertSame(10, $reads);

            $withChatExcluded = [...$expected, ...$withoutChat];
            usort($withChatExcluded, fn (array $a, array $b) => $a['start'] <=> $b['start']);
            [$result, $reads] = $run(true);
            $this->assertSame($withChatExcluded, $result);
            $this->assertCount(18, $result);
            $this->assertSame(12, $reads);

            $lesson('E', '2030-01-03', ['recording_attached_at' => '2030-01-03 00:02:00']);
            [$result, $reads] = $run(false);
            $this->assertSame(array_values(array_filter($expected, fn (array $row) => $row['course_id'] !== $courses['E'])), $result);
            $this->assertCount(12, $result);
            $this->assertSame(9, $reads);
        } finally {
            date_default_timezone_set($oldTimezone);
        }
    }
}
