<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ActivationCompletionMetricsReadQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_stream_completion_uses_one_batched_read_without_changing_counts(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config([
            'features.activation_completion_metrics' => true,
            'activation_metrics.completion_lesson_ratio' => 0.8,
            'activation_metrics.completion_rows' => 0,
            'activation_metrics.min_denominator' => 1,
        ]);
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $staff = User::factory()->create(['role' => Roles::TEACHER]);
        [$first, $second, $outside] = User::factory()->count(3)->create(['role' => null])->all();
        $course = Course::factory()->create();
        $this->actingAs($admin);

        $this->assertSame([], $this->groupRows(0));

        for ($i = 1; $i <= 8; $i++) {
            $group = Group::factory()->create(['name' => 'Учебный поток '.$i]);
            foreach ([$first, $second, $staff] as $user) {
                DB::table('group_user')->insert(['group_id' => $group->id, 'user_id' => $user->id]);
            }

            foreach (range(1, 2) as $lessonNo) {
                $lesson = Lesson::factory()->for($course)->create(['group_id' => $group->id]);
                foreach ([$first, $second, $staff, $outside] as $user) {
                    DB::table('lesson_user')->insert([
                        'lesson_id' => $lesson->id,
                        'user_id' => $user->id,
                        'is_completed' => ($user->is($first) && ($i === 1 || $lessonNo === 1))
                            || $user->is($staff) || $user->is($outside),
                    ]);
                }
            }

            if ($i === 2 || $i === 8) {
                $rows = $this->groupRows($i);
                $this->assertCount($i, $rows);
                $this->assertSame(['2', '2', '50,0 % (1 / 2, порог 2 ур.)'], $rows['Учебный поток 1']);
                foreach (range(2, $i) as $groupNo) {
                    $this->assertSame(
                        ['2', '2', '0,0 % (0 / 2, порог 2 ур.)'],
                        $rows['Учебный поток '.$groupNo],
                    );
                }
            }
        }

        Queue::assertNothingPushed();
    }

    /** @return array<string, list<string>> */
    private function groupRows(int $groupCount): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->get('/admin/activation-completion-metrics')->assertOk();
            $reads = collect(DB::getQueryLog())->filter(fn (array $entry): bool => preg_match(
                '/\bfrom\s+["\x60]?lesson_user\b/i',
                $entry['query'],
            ) === 1);
            // Один старый запрос для курсов и не больше одного для потоков.
            $this->assertCount($groupCount === 0 ? 1 : 2, $reads);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $rows = [];
        foreach ($xpath->query('//*[@data-testid="completion-groups"]/tbody/tr') as $row) {
            $cells = [];
            foreach ($xpath->query('td', $row) as $cell) {
                $cells[] = $xpath->evaluate('normalize-space(.)', $cell);
            }
            $rows[array_shift($cells)] = $cells;
        }

        return $rows;
    }
}
