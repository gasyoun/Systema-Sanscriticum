<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PublicScheduleWidgetProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_widget_reads_only_course_heading_fields_for_public_posts(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->travelTo(now()->startOfHour());
        config(['features.schedule_full_post' => true]);

        $courses = collect();
        foreach (range(1, 12) as $number) {
            $course = Course::factory()->create([
                'title' => sprintf('Курс %02d', $number),
                'description' => str_repeat('synthetic description ', 500),
                'teacher_notes' => str_repeat('synthetic notes ', 500),
                'audience' => str_repeat('synthetic audience ', 500),
            ]);
            $courses->push($course);
            if ($number === 2) {
                foreach (['Группа Альфа', 'Группа Бета'] as $name) {
                    $group = Group::factory()->create(['name' => $name]);
                    $course->groups()->attach($group->id);
                    Schedule::create([
                        'title' => 'Занятие',
                        'group_id' => $group->id,
                        'start' => now()->addDay(),
                    ]);
                }
                // A direct session still belongs to the course in addition to two group posts.
                Schedule::create(['title' => 'Обзорная встреча', 'course_id' => $course->id, 'start' => now()->addDay(), 'is_overview' => true]);

                continue;
            }

            Schedule::create([
                'title' => 'Занятие',
                'course_id' => $course->id,
                'start' => $number === 3 || $number === 4 ? now()->subMinutes(30) : now()->addDay(),
                'end' => $number === 3 ? now()->addMinutes(30) : null,
            ]);
        }

        $past = Course::factory()->create(['title' => 'А — завершённый']);
        $hidden = Course::factory()->hidden()->create(['title' => 'Б — скрытый']);
        $inactive = Course::factory()->create(['title' => 'В — неактивный', 'is_active' => false]);
        foreach ([$past, $hidden, $inactive] as $course) {
            Schedule::create([
                'title' => 'Занятие',
                'course_id' => $course->id,
                'start' => $course->is($past) ? now()->subHours(Schedule::DEFAULT_DURATION_HOURS + 1) : now()->addDay(),
            ]);
        }

        $retrieved = [];
        Course::retrieved(static function (Course $course) use (&$retrieved): void {
            $retrieved[] = $course->getAttributes();
        });

        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->get('/widgets/schedule')
            ->assertOk()
            ->assertSee('Полные расписания курсов')
            ->assertSeeInOrder($courses->take(10)->pluck('title')->all())
            ->assertSee('Группа Альфа')
            ->assertSee('Группа Бета')
            ->assertSee('Обзорное занятие')
            ->assertDontSee($past->title)
            ->assertDontSee($hidden->title)
            ->assertDontSee($inactive->title)
            ->assertDontSee($courses[10]->title)
            ->assertDontSee($courses[11]->title);
        $this->assertSame(12, substr_count($response->getContent(), 'data-msk-timestamp="'));

        $firstRead = $retrieved;
        $firstQueries = DB::getQueryLog();

        $retrieved = [];
        DB::flushQueryLog();
        $this->travel(Schedule::DEFAULT_DURATION_HOURS)->hours();
        $this->get('/widgets/schedule')
            ->assertOk()
            ->assertSeeInOrder([$courses[0]->title, $courses[1]->title, ...$courses->slice(4)->pluck('title')->all()])
            ->assertDontSee($courses[2]->title)
            ->assertDontSee($courses[3]->title);
        $secondRead = $retrieved;
        $secondQueries = DB::getQueryLog();

        $retrieved = [];
        DB::flushQueryLog();
        config(['features.schedule_full_post' => false]);
        $this->get('/widgets/schedule')->assertOk()->assertDontSee('Полные расписания курсов');
        $this->assertSame([], $retrieved);
        $disabledQueries = DB::getQueryLog();
        DB::disableQueryLog();

        // No schedule or course writes during the guest reads.
        foreach (array_merge($firstQueries, $secondQueries, $disabledQueries) as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
        }

        $this->assertCount(10, $firstRead);
        $this->assertCount(10, $secondRead);
        foreach (array_merge($firstRead, $secondRead) as $course) {
            $this->assertSame(['id', 'title'], array_keys($course));
        }
    }
}
