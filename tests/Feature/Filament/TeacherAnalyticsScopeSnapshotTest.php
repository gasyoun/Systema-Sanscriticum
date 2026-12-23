<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\TeacherAnalytics as TeacherAnalyticsPage;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonView;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Models\WebinarAttendance;
use App\Services\TeacherAnalytics;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class TeacherAnalyticsScopeSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_panels_share_one_course_scope_and_the_next_get_refreshes_it(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-17 10:00:00'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$alice, $aliceUser] = $this->teacher('Синтетический преподаватель А');
        [$boris, $borisUser] = $this->teacher('Синтетический преподаватель Б');
        [$empty, $emptyUser] = $this->teacher('Синтетический преподаватель без курсов');
        $this->courseWithActivity($alice, 'Альфа');
        $this->courseWithActivity($boris, 'Бета');

        $liveService = TeacherAnalytics::for($alice->id);
        $this->assertCount(1, $liveService->courseIds());

        $this->actingAs($aliceUser);
        [$before, $beforeReads] = $this->getAnalytics($alice->id);
        $before->assertSeeText('Фикстура курса Альфа')->assertSeeText('Фикстура вебинара Альфа');
        $this->assertSame('1', $this->lessonTotal($before));

        $this->courseWithActivity($alice, 'Гамма');
        $this->assertCount(2, $liveService->courseIds());
        [$fresh, $freshReads] = $this->getAnalytics($alice->id);
        $fresh->assertSeeText('Фикстура курса Альфа')->assertSeeText('Фикстура курса Гамма')
            ->assertSeeText('Фикстура вебинара Гамма');
        $this->assertSame('2', $this->lessonTotal($fresh));

        $this->actingAs($borisUser);
        [$second, $secondReads] = $this->getAnalytics($boris->id);
        $second->assertSeeText('Фикстура курса Бета')->assertSeeText('Фикстура вебинара Бета')
            ->assertDontSeeText('Фикстура курса Гамма');
        $this->assertSame('1', $this->lessonTotal($second));

        $this->actingAs($emptyUser);
        [$blank, $blankReads] = $this->getAnalytics($empty->id);
        $blank->assertSeeText('Пока нет данных о просмотрах уроков.');
        $this->assertSame('0', $this->lessonTotal($blank));

        $this->assertSame([1, 1, 1, 1], [$beforeReads, $freshReads, $secondReads, $blankReads]);
    }

    /** @return array{Teacher, User} */
    private function teacher(string $name): array
    {
        $teacher = Teacher::create(['name' => $name]);

        return [$teacher, User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id])];
    }

    private function courseWithActivity(Teacher $teacher, string $suffix): void
    {
        $course = Course::withoutEvents(fn (): Course => Course::factory()->create([
            'title' => 'Фикстура курса '.$suffix,
            'teacher_id' => $teacher->id,
        ]));
        $lesson = Lesson::factory()->for($course)->create(['sort_order' => 1]);
        $student = User::factory()->create(['name' => 'Синтетический ученик '.$suffix]);
        LessonView::create([
            'user_id' => $student->id,
            'lesson_id' => $lesson->id,
            'course_id' => $course->id,
            'first_opened_at' => now()->subDay(),
            'last_opened_at' => now(),
            'open_count' => 1,
            'is_completed' => false,
        ]);
        $student->completedLessons()->attach($lesson->id, ['is_completed' => true]);
        $schedule = Schedule::withoutEvents(fn (): Schedule => Schedule::create([
            'title' => 'Фикстура вебинара '.$suffix,
            'course_id' => $course->id,
            'start' => now()->subDay(),
        ]));
        WebinarAttendance::withoutEvents(fn () => WebinarAttendance::create([
            'schedule_id' => $schedule->id,
            'user_id' => $student->id,
            'zoom_participant_uuid' => 'fixture-'.$course->id,
            'joined_at' => now()->subDay(),
            'duration_seconds' => 1800,
        ]));
    }

    /** @return array{TestResponse, int} */
    private function getAnalytics(int $teacherId): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(TeacherAnalyticsPage::getUrl())->assertOk()
                ->assertDontSee('analyticsSnapshot', false);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $reads = array_values(array_filter($queries, function (array $entry): bool {
            $sql = strtolower(str_replace(['"', chr(96)], '', $entry['query']));

            return $sql === 'select id from courses where teacher_id = ?';
        }));
        $this->assertNotEmpty($reads);
        foreach ($reads as $entry) {
            $this->assertSame([$teacherId], $entry['bindings']);
        }
        $this->assertSame([], array_values(array_filter($queries, fn (array $entry): bool => preg_match('/^\s*(insert|delete|update|replace)\b/i', $entry['query']) === 1)));

        return [$response, count($reads)];
    }

    private function lessonTotal(TestResponse $response): string
    {
        return (new Crawler($response->getContent()))
            ->filterXPath('//div[normalize-space(.)="Уроков в курсах"]/following-sibling::div[1]')->text();
    }
}
