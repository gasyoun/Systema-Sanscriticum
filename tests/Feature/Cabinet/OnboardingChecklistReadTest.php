<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\Course;
use App\Models\Group;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Activity\CabinetTelemetry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class OnboardingChecklistReadTest extends TestCase
{
    use RefreshDatabase;

    private int $courseSequence = 0;

    public function test_dashboard_reads_the_course_and_homework_requirement_without_loading_the_cohort_ids(): void
    {
        config(['features.cabinet_hybrid' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        $this->app->instance(CabinetTelemetry::class, new class
        {
            public function emit(User $user, string $event, array $data = [], ?Request $request = null): void {}
        });

        $firstGroup = Group::create(['name' => 'Учебная группа без ДЗ']);
        $secondGroup = Group::create(['name' => 'Учебная группа с ДЗ']);
        $foreign = Group::create(['name' => 'Другая учебная группа']);
        $this->course($foreign, true);
        $this->course($firstGroup, true, active: false);
        [$primary] = $this->course($firstGroup, false);
        for ($i = 0; $i < 23; $i++) {
            $this->course($firstGroup, false);
        }
        [$secondary, $lesson] = $this->course($secondGroup, true);

        $noCourse = $this->student('FIXOBS01');
        $noHomework = $this->student('FIXOBS02', $firstGroup);
        $draft = $this->student('FIXOBS03', $firstGroup, $secondGroup);
        $submitted = $this->student('FIXOBS04', $firstGroup, $secondGroup);
        foreach ([
            [$draft, HomeworkSubmission::STATUS_DRAFT],
            [$submitted, HomeworkSubmission::STATUS_SUBMITTED],
        ] as [$reader, $status]) {
            DB::table('homework_submissions')->insert([
                'user_id' => $reader->id,
                'course_id' => $secondary->id,
                'lesson_id' => $lesson->id,
                'status' => $status,
                'last_activity_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $results = [];
        foreach ([
            [$noCourse, null, true, 0],
            [$noHomework, $primary, true, 0],
            [$draft, $primary, false, 1],
            [$submitted, $primary, true, 1],
        ] as [$reader, $course, $isDone, $submissionReadCount]) {
            [$block, $reads] = $this->checklist($reader);
            $this->assertCount(4, $block->filter('li'));
            $this->assertSame($isDone, $block->filter('li')->eq(2)->filter('i.fa-check')->count() === 1);
            $this->assertStringContainsString($isDone ? '1 / 4' : '0 / 4', $block->text());
            $href = $course ? route('student.course', $course->slug) : null;
            foreach ([0, 1] as $i) {
                $link = $block->filter('li')->eq($i)->filter('a');
                $this->assertSame($href, $link->count() ? $link->attr('href') : null);
            }
            $results[] = [
                'actual' => $reads,
                'count' => $submissionReadCount,
                'reader' => $reader,
            ];
        }

        foreach ($results as ['actual' => $reads, 'count' => $submissionReadCount, 'reader' => $reader]) {
            $this->assertCount(1, $reads['course_summary']);
            $this->assertSame([], $reads['legacy']);
            $this->assertCount($submissionReadCount, $reads['submissions']);
            if ($submissionReadCount) {
                $this->assertSame([$reader->id, HomeworkSubmission::STATUS_DRAFT], $reads['submissions'][0]['bindings']);
            }
        }

        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    /** @return array{Course, Lesson} */
    private function course(Group $group, bool $hasHomework, bool $active = true): array
    {
        $course = Course::factory()->create([
            'slug' => 'fixture-onboarding-'.(++$this->courseSequence),
            'is_active' => $active,
        ]);
        $course->groups()->attach($group->id);
        $lesson = Lesson::factory()->for($course)->create([
            'group_id' => null,
            'homework_enabled' => $hasHomework,
        ]);

        return [$course, $lesson];
    }

    private function student(string $referral, Group ...$groups): User
    {
        $student = User::factory()->create(['referral_code' => $referral]);
        $student->groups()->attach(array_map(fn (Group $group): int => (int) $group->id, $groups));

        return $student;
    }

    /** @return array{Crawler, array<string, list<array<string, mixed>>>} */
    private function checklist(User $user): array
    {
        $this->actingAs($user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('student.dashboard'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $reads = ['course_summary' => [], 'legacy' => [], 'submissions' => []];
        foreach ($queries as $entry) {
            $sql = strtolower(str_replace(['"', chr(96)], '', $entry['query']));
            if (str_contains($sql, 'as onboarding_has_homework')) {
                $reads['course_summary'][] = $entry;
            } elseif (str_starts_with($sql, 'select id from courses where is_active')
                || (str_starts_with($sql, 'select id, slug from courses where') && str_contains($sql, 'order by id asc limit 1'))
                || (str_starts_with($sql, 'select exists(select * from lessons') && str_contains($sql, 'homework_enabled'))) {
                $reads['legacy'][] = $entry;
            } elseif (str_starts_with($sql, 'select exists(select * from homework_submissions')
                && str_contains($sql, 'status != ?')) {
                $reads['submissions'][] = $entry;
            }
        }
        $this->assertSame([], array_values(array_filter($queries, fn (array $entry) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $entry['query']) === 1)));

        return [
            (new Crawler($response->getContent()))
                ->filterXPath('//div[contains(@class, "border-orange-100 bg-gradient-to-br from-orange-50") and .//h3[contains(., "С чего начать")]]'),
            $reads,
        ];
    }
}
