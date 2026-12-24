<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PostCourseScheduleCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function flag_off_short_circuits_everything(): void
    {
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-1001']);
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        $this->artisan('courses:post-schedule', ['courseId' => $group->id, '--due' => true])
            ->expectsOutputToContain('SCHEDULE_FULL_POST')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    /** @test */
    public function dry_run_prints_text_without_sending(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        $this->artisan('courses:post-schedule', ['courseId' => $course->id, '--dry' => true])
            ->expectsOutputToContain('1-е занятие: 7 марта 2026 (суббота), 11:00')
            ->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('schedule_posts', 0);
    }

    /** @test */
    public function sweep_sends_changed_and_skips_unchanged(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-1001']);
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        // Первый свип: отправка.
        $this->artisan('courses:post-schedule', ['--due' => true])->assertSuccessful();
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);

        // Второй свип в тот же день: текст не изменился — тишина.
        $this->artisan('courses:post-schedule', ['--due' => true])->assertSuccessful();
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }

    /** @test */
    public function without_args_and_due_fails_with_hint(): void
    {
        config(['features.schedule_full_post' => true]);

        $this->artisan('courses:post-schedule')
            ->expectsOutputToContain('--due')
            ->assertFailed();
    }

    /**
     * MG 14-12-2026: свип видит веху старта, даже когда расписание не
     * менялось месяцами; повторный свип второй пост не шлёт.
     *
     * @test
     */
    public function sweep_fires_the_start_milestone_without_a_schedule_change(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-1003']);
        Schedule::create(['title' => 'Курс X', 'start' => Carbon::parse('2026-06-06 11:00'), 'group_id' => $group->id]);
        Schedule::where('group_id', $group->id)->update(['updated_at' => now()->subDays(30)]);

        // Далеко до старта — свип молчит.
        $this->artisan('courses:post-schedule', ['--due' => true])->assertSuccessful();
        Queue::assertNothingPushed();

        // Окно старта открылось, расписание при этом не трогали.
        $this->travelTo(Carbon::parse('2026-05-31 09:00'));
        $this->artisan('courses:post-schedule', ['--due' => true])->assertSuccessful();
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);

        // Повторный свип: веха уже закрыта — тишина.
        $this->artisan('courses:post-schedule', ['--due' => true])->assertSuccessful();
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }

    /**
     * MG 14-12-2026: ручной вызов курса — явное действие человека, он
     * остаётся ПОЛНЫМ; свип после изменения расписания шлёт следующие 4.
     *
     * @test
     */
    public function manual_run_is_full_while_sweep_after_a_change_is_next_four(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-13 09:00'));

        $course = Course::factory()->create();
        $group = Group::factory()->create(['telegram_chat_id' => '-1002']);
        $course->groups()->attach($group->id);

        $starts = ['2026-12-19', '2026-12-26', '2027-01-02', '2027-01-09', '2027-01-16', '2027-01-23'];
        foreach ($starts as $start) {
            Schedule::create(['title' => 'Грамматика по Кочергиной гр.64', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        // Ручной прогон курса — полный пост.
        $this->artisan('courses:post-schedule', ['courseId' => $course->id])->assertSuccessful();
        Queue::assertPushed(SendZapisiBotMessageJob::class, fn (SendZapisiBotMessageJob $job): bool => str_contains($job->text, '6-е занятие'));

        // Изменение расписания → свип → короткий вариант (следующие 4).
        Schedule::where('group_id', $group->id)->orderBy('start')->first()
            ->update(['start' => Carbon::parse('2026-12-20 11:00')]);

        $this->artisan('courses:post-schedule', ['--due' => true])->assertSuccessful();

        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return str_contains($job->text, '4-е занятие') && ! str_contains($job->text, '5-е занятие');
        });
    }
}
