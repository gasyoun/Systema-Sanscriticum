<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendTelegramChatMessageJob;
use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\SchedulePost;
use App\Services\Schedule\SchedulePostSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SchedulePostSenderTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function flag_off_means_nothing_is_sent(): void
    {
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100123']);
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        $sent = app(SchedulePostSender::class)->sendForGroup($group);

        $this->assertNull($sent);
        Queue::assertNothingPushed();
    }

    /** @test */
    public function it_sends_and_remembers_hash(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100123']);
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        $sent = app(SchedulePostSender::class)->sendForGroup($group);

        $this->assertNotNull($sent);
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
        $this->assertDatabaseHas('schedule_posts', ['group_id' => $group->id]);

        // Тот же текст — повторной отправки нет (hash-память, не только guard).
        $again = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNull($again);
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);

        // Расписание изменилось (перенос даты) — пост уходит заново.
        Schedule::where('group_id', $group->id)->first()->update(['start' => Carbon::parse('2026-03-14 11:00')]);
        $afterMove = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($afterMove);
        Queue::assertPushed(SendZapisiBotMessageJob::class, 2);

        // force обходит hash-память.
        $forced = app(SchedulePostSender::class)->sendForGroup($group, force: true);
        $this->assertNotNull($forced);
        Queue::assertPushed(SendZapisiBotMessageJob::class, 3);
    }

    /** @test */
    public function group_without_chat_id_is_skipped(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => null]);
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        $this->assertNull(app(SchedulePostSender::class)->sendForGroup($group));
        Queue::assertNothingPushed();
    }

    /** @test */
    public function sweep_picks_groups_with_recently_changed_schedules(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $changed = Group::factory()->create(['telegram_chat_id' => '-1001']);
        $old = Group::factory()->create(['telegram_chat_id' => '-1002']);
        $noChat = Group::factory()->create(['telegram_chat_id' => null]);

        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $changed->id]);
        Schedule::create(['title' => 'B', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $old->id]);
        Schedule::create(['title' => 'C', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $noChat->id]);

        // Старая группа ничего не меняла (updated_at давно).
        Schedule::where('group_id', $old->id)->update(['updated_at' => now()->subDays(3)]);

        $groups = app(SchedulePostSender::class)->changedGroups(24);

        $ids = $groups->pluck('id')->all();
        $this->assertContains($changed->id, $ids);
        $this->assertNotContains($old->id, $ids);
        $this->assertNotContains($noChat->id, $ids);

        // Свип отправляет только изменившимся.
        foreach ($groups as $g) {
            app(SchedulePostSender::class)->sendForGroup($g);
        }
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }

    /** @test */
    public function soft_deleted_schedule_counts_as_change(): void
    {
        config(['features.schedule_full_post' => true]);

        $group = Group::factory()->create(['telegram_chat_id' => '-1001']);
        $schedule = Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);
        Schedule::where('group_id', $group->id)->update(['updated_at' => now()->subDays(2)]);

        $schedule->delete(); // soft delete: updated_at обновится

        $this->assertContains($group->id, app(SchedulePostSender::class)->changedGroups(24)->pluck('id')->all());
    }

    /** @test */
    public function send_for_course_reports_counts(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();

        $course = Course::factory()->create();
        $g1 = Group::factory()->create(['telegram_chat_id' => '-1001']);
        $g2 = Group::factory()->create(['telegram_chat_id' => null]);
        $course->groups()->attach([$g1->id, $g2->id]);

        $this->travelTo(Carbon::parse('2026-03-01 09:00')); // H8903: занятия ещё впереди

        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $g1->id]);

        $result = app(SchedulePostSender::class)->sendForCourse($course);

        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, $result['skipped']);
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }

    /**
     * H4846: пост идёт ботом @zapisi_ORSbot — основной бот в чатах обучения не
     * состоит, его sendMessage туда = 400 «chat not found» (прод 11–14.09.2026).
     *
     * @test
     */
    public function post_goes_via_zapisi_bot_not_main_bot(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();

        $group = Group::factory()->create(['telegram_chat_id' => '-1009990000001']);
        $this->travelTo(Carbon::parse('2026-03-01 09:00')); // H8903: группа ещё идёт
        Schedule::create(['title' => 'A', 'start' => Carbon::parse('2026-03-07 11:00'), 'group_id' => $group->id]);

        app(SchedulePostSender::class)->sendForGroup($group);

        Queue::assertNotPushed(SendTelegramChatMessageJob::class);
        Queue::assertPushed(
            SendZapisiBotMessageJob::class,
            fn (SendZapisiBotMessageJob $job): bool => $job->chatId === '-1009990000001' && $job->kind === 'schedule_post',
        );
    }

    /**
     * MG 14-12-2026: полное расписание — только 2 раза за курс: веха старта
     * и веха финиша (осталось ≤ 4 занятия). Между ними — тишина.
     *
     * @test
     */
    public function full_schedule_is_posted_only_at_start_and_near_finish(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100701']);
        foreach ([
            '2026-03-07', '2026-03-14', '2026-03-21', '2026-03-28',
            '2026-04-04', '2026-04-11', '2026-04-18', '2026-04-25',
        ] as $start) {
            Schedule::create(['title' => 'Курс X', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        // До старта меньше недели — стартовый полный пост, один раз.
        $start = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($start);
        $this->assertStringContainsString('<b>8-е занятие</b>', (string) $start);
        $this->assertNull(app(SchedulePostSender::class)->sendForGroup($group));
        $row = SchedulePost::query()->where('group_id', $group->id)->first();
        $this->assertNotNull($row?->start_sent_at);
        $this->assertNull($row?->end_sent_at);

        // Прошло 6 занятий, осталось 2 — финишная веха: второй и последний полный пост.
        $this->travelTo(Carbon::parse('2026-04-12 09:00'));
        $finish = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($finish);
        $this->assertStringContainsString('<b>7-е занятие</b>', (string) $finish);
        $this->assertStringContainsString('<b>8-е занятие</b>', (string) $finish);
        $this->assertNull(app(SchedulePostSender::class)->sendForGroup($group));

        $row = SchedulePost::query()->where('group_id', $group->id)->first();
        $this->assertNotNull($row?->end_sent_at);
        Queue::assertPushed(SendZapisiBotMessageJob::class, 2);
    }

    /**
     * Далеко до старта расписание не публикуется (в т.ч. при генерации
     * заранее): первый пост ждёт окно начала курса.
     *
     * @test
     */
    public function course_far_before_start_waits_for_the_start_milestone(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100702']);
        Schedule::create(['title' => 'Курс X', 'start' => Carbon::parse('2026-06-06 11:00'), 'group_id' => $group->id]);

        $this->assertNull(app(SchedulePostSender::class)->sendForGroup($group));
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('schedule_posts', 0);

        $this->travelTo(Carbon::parse('2026-05-31 09:00')); // до старта 6 дней
        $sent = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($sent);
        $this->assertNotNull(SchedulePost::query()->where('group_id', $group->id)->first()?->start_sent_at);
    }

    /**
     * Корректировка между вехами — дополнительный короткий пост (следующие 4)
     * без сброса отметок старта/финиша.
     *
     * @test
     */
    public function correction_between_milestones_sends_the_next_four_and_keeps_milestones(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100703']);
        foreach ([
            '2026-03-07', '2026-03-14', '2026-03-21', '2026-03-28',
            '2026-04-04', '2026-04-11', '2026-04-18', '2026-04-25',
        ] as $start) {
            Schedule::create(['title' => 'Курс X', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        app(SchedulePostSender::class)->sendForGroup($group); // стартовый полный

        // Перенос второго занятия: расписание изменилось между вехами.
        Schedule::where('group_id', $group->id)->orderBy('start')->skip(1)->first()
            ->update(['start' => Carbon::parse('2026-03-15 11:00')]);

        $correction = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($correction);
        $this->assertStringContainsString('<b>4-е занятие</b>', (string) $correction);
        $this->assertStringNotContainsString('5-е занятие', (string) $correction);
        $this->assertNull(app(SchedulePostSender::class)->sendForGroup($group));

        $row = SchedulePost::query()->where('group_id', $group->id)->first();
        $this->assertNotNull($row?->start_sent_at);
        $this->assertNull($row?->end_sent_at);
        Queue::assertPushed(SendZapisiBotMessageJob::class, 2);
    }

    /**
     * H8903 (MG 13-12-2026): закончившийся поток не получает пост расписания
     * вовсе — ни полный, ни короткий.
     *
     * @test
     */
    public function finished_group_never_gets_a_schedule_post(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2028-06-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100555']);
        foreach (['2027-03-06', '2027-03-13'] as $start) {
            Schedule::create(['title' => 'Курс X гр.9', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        // У закончившегося потока вехи не срабатывают — только короткий вариант.
        $this->assertSame(SchedulePostSender::MODE_NEXT4, SchedulePostSender::modeForGroup($group));

        // H8903 (MG 13-12-2026): «если курс закончился, он закончился» — в чат
        // закончившегося потока не уходит НИЧЕГО, даже короткий вариант.
        $sent = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNull($sent);
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('schedule_posts', 0);

        // Даже с прошлой отправкой в истории закончившаяся группа остаётся
        // без поста.
        SchedulePost::query()->create([
            'group_id' => $group->id,
            'text_hash' => 'stale',
            'sent_at' => Carbon::parse('2027-01-01 09:00'),
            'full_sent_at' => Carbon::parse('2027-01-01 09:00'),
        ]);

        $this->assertSame(SchedulePostSender::MODE_NEXT4, SchedulePostSender::modeForGroup($group));
        $this->assertNull(app(SchedulePostSender::class)->sendForGroup($group, force: true));
        Queue::assertNothingPushed();
    }

    /**
     * H8903: чат переживает поток. Если у продолжения (другая группа того же
     * курса) ТОТ ЖЕ чат обучения, пост в этот чат приходит от ЖИВОЙ группы и
     * несёт её занятия — а от закончившейся не приходит ничего.
     *
     * @test
     */
    public function shared_chat_is_fed_by_the_live_stream_not_the_finished_one(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2028-06-05 09:00')); // окно старта живого потока

        $chat = '-100777000';
        $finished = Group::factory()->create(['telegram_chat_id' => $chat]);
        $live = Group::factory()->create(['telegram_chat_id' => $chat]);

        Schedule::create(['title' => 'Курс X гр.1', 'start' => Carbon::parse('2027-03-06 11:00'), 'group_id' => $finished->id]);
        Schedule::create(['title' => 'Курс X гр.2', 'start' => Carbon::parse('2028-06-10 11:00'), 'group_id' => $live->id]);

        $sender = app(SchedulePostSender::class);

        $this->assertNull($sender->sendForGroup($finished));
        $this->assertNotNull($sender->sendForGroup($live));

        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
        Queue::assertPushed(
            SendZapisiBotMessageJob::class,
            fn (SendZapisiBotMessageJob $job): bool => $job->chatId === $chat
                && str_contains($job->text, '10 июня 2028')
                && ! str_contains($job->text, '6 марта 2027'),
        );
    }

    /** @test */
    public function explicit_next4_mode_never_sends_the_full_tail(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();

        $group = Group::factory()->create(['telegram_chat_id' => '-100888']);
        $starts = ['2027-03-06', '2027-03-13', '2027-03-20', '2027-03-27', '2027-04-03'];
        foreach ($starts as $start) {
            Schedule::create(['title' => 'Курс X', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        $sent = app(SchedulePostSender::class)->sendForGroup($group, mode: SchedulePostSender::MODE_NEXT4);

        $this->assertNotNull($sent);
        $this->assertStringContainsString('<b>4-е занятие</b>', (string) $sent);
        $this->assertStringNotContainsString('5-е занятие', (string) $sent);
        // Явный короткий вариант не закрывает вехи полного поста.
        $row = SchedulePost::query()->where('group_id', $group->id)->first();
        $this->assertNull($row?->start_sent_at);
        $this->assertNull($row?->end_sent_at);
    }

    /**
     * Время идёт, занятия становятся прошедшими — это не корректировка
     * расписания и не повод для еженедельного поста.
     *
     * @test
     */
    public function passing_lessons_alone_do_not_make_the_schedule_look_changed(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100704']);
        foreach ([
            '2026-03-07', '2026-03-14', '2026-03-21', '2026-03-28',
            '2026-04-04', '2026-04-11', '2026-04-18', '2026-04-25',
        ] as $start) {
            Schedule::create([
                'title' => 'Курс X',
                'start' => Carbon::parse($start.' 11:00'),
                'group_id' => $group->id,
            ]);
        }

        $this->assertNotNull(app(SchedulePostSender::class)->sendForGroup($group));
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);

        $this->travelTo(Carbon::parse('2026-03-09 09:00'));
        $this->assertNull(app(SchedulePostSender::class)->sendForGroup($group));
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }
}
