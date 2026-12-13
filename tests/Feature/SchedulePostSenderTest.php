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
     * H8890 (MG 13-12-2026): «Полное — только раз в год. Если что-то
     * меняется — давать следующие 4». Первый пост группы — полный, каждое
     * изменение в течение года — короткий вариант, после года — снова полный.
     *
     * @test
     */
    public function full_post_once_a_year_changes_send_only_the_next_four(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-13 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100777']);
        $starts = ['2026-12-19', '2026-12-26', '2027-01-02', '2027-01-09', '2027-01-16', '2027-01-23'];
        foreach ($starts as $start) {
            Schedule::create(['title' => 'Грамматика по Кочергиной гр.64', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        $first = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($first);
        $this->assertStringContainsString('<b>6-е занятие</b>', (string) $first); // полный: весь хвост
        $this->assertNotNull(SchedulePost::query()->where('group_id', $group->id)->first()?->full_sent_at);

        // Перенос одного занятия: текст изменился, но полного в этом году уже не будет.
        Schedule::where('group_id', $group->id)->orderBy('start')->first()
            ->update(['start' => Carbon::parse('2026-12-20 11:00')]);

        $second = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($second);
        $this->assertStringContainsString('<b>1-е занятие</b>: 20 декабря 2026', (string) $second);
        $this->assertStringContainsString('<b>4-е занятие</b>: 9 января 2027', (string) $second);
        $this->assertStringNotContainsString('5-е занятие', (string) $second); // только следующие 4

        // Год истёк — свип снова имеет право на полный пост: добавляем шесть
        // будущих занятий, полный вариант несёт их все, короткий — только четыре.
        $this->travelTo(Carbon::parse('2027-12-14 09:00'));
        foreach (['2028-01-01', '2028-01-08', '2028-01-15', '2028-01-22', '2028-01-29', '2028-02-05'] as $start) {
            Schedule::create(['title' => 'Грамматика по Кочергиной гр.64', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        $annual = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNotNull($annual);
        $this->assertStringContainsString('12-е занятие', (string) $annual);

        Queue::assertPushed(SendZapisiBotMessageJob::class, 3);
    }

    /**
     * H8897 (MG 13-12-2026): годовое обновление — «только если группа ещё
     * продолжается, зомби воскрешать не надо». Закончившийся поток не получает
     * полный пост даже когда календарь говорит «пора» и даже когда полного у
     * него не было ни разу.
     *
     * @test
     */
    public function finished_group_never_gets_the_annual_full_post(): void
    {
        config(['features.schedule_full_post' => true]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2028-06-01 09:00'));

        $group = Group::factory()->create(['telegram_chat_id' => '-100555']);
        foreach (['2027-03-06', '2027-03-13'] as $start) {
            Schedule::create(['title' => 'Курс X гр.9', 'start' => Carbon::parse($start.' 11:00'), 'group_id' => $group->id]);
        }

        // Полного не было вовсе: идущей группе это дало бы MODE_FULL.
        $this->assertSame(SchedulePostSender::MODE_NEXT4, SchedulePostSender::modeForGroup($group));

        // H8903 (MG 13-12-2026): «если курс закончился, он закончился» — в чат
        // закончившегося потока не уходит НИЧЕГО, даже короткий вариант.
        $sent = app(SchedulePostSender::class)->sendForGroup($group);
        $this->assertNull($sent);
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('schedule_posts', 0);

        // Даже с давно истёкшим годовым счётчиком закончившаяся группа остаётся
        // на коротком варианте.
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
        $this->travelTo(Carbon::parse('2028-06-01 09:00'));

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
        // Явный короткий вариант не сбрасывает годовой счётчик полного поста.
        $this->assertNull(SchedulePost::query()->where('group_id', $group->id)->first()?->full_sent_at);
    }
}
