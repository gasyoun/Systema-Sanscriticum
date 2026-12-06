<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\NotifyScheduleConfirmDraft;
use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleConfirmation;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Telegram\DateAwareCancelService;
use App\Services\Telegram\ScheduleConfirmCallbackService;
use App\Services\Telegram\ScheduleConfirmService;
use App\Services\Telegram\ScheduleDraftCommandService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Подтверждение расписания преподавателем (пилот, MG 01-12-2026).
 *
 * До подтверждения пост расписания уходит преподавателю в личку, а не в
 * общий чат; подтверждение публикует его в группу и привязывается к версии
 * (sha256). Изменение расписания обесценивает подтверждение.
 */
class ScheduleConfirmTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP_CHAT = '-100555';

    private const TEACHER_TG = 471824146;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]], 200)]);
        Cache::forget('marketing_setting.singleton');
        config()->set('services.telegram.student_bot_token', 'test-token');
        config()->set('services.telegram.bot_token', 'test-token');
    }

    private function seedWorld(): array
    {
        $teacher = Teacher::create(['name' => 'Толчельников Иван']);
        $course = Course::create([
            'title' => 'Традиции толкования упанишад',
            'slug' => 'crs-'.substr(md5(uniqid('', true)), 0, 10),
            'teacher_id' => $teacher->id,
        ]);
        $group = Group::create(['name' => 'Поток 2026', 'telegram_chat_id' => self::GROUP_CHAT]);
        $course->groups()->attach($group->id);
        $user = User::create([
            'name' => 'Иван',
            'email' => 'ivan@example.test',
            'password' => bcrypt('secret123'),
            'role' => 'teacher',
            'teacher_id' => $teacher->id,
            'telegram_id' => self::TEACHER_TG,
        ]);

        $this->lesson($group->id, now()->addDays(7), 'Занятие 1 (#8, 07.12.26)');
        $this->lesson($group->id, now()->addDays(14), 'Занятие 2 (#9, 14.12.26)');

        return [$teacher, $course, $group, $user];
    }

    private function lesson(int $groupId, Carbon $start, string $title): Schedule
    {
        return Schedule::create([
            'title' => $title,
            'start' => $start->format('Y-m-d').' 20:00:00',
            'end' => $start->format('Y-m-d').' 21:00:00',
            'group_id' => $groupId,
            'link' => 'https://zoom.us/j/x',
        ]);
    }

    private function enablePilot(Group $group): void
    {
        config()->set('services.telegram_zapisi.schedule_confirm_enabled', true);
        config()->set('services.telegram_zapisi.schedule_confirm_group_ids', [$group->id]);
    }

    /** @return array{user: User, role: string, teacher: Teacher} */
    private function actor(User $user, Teacher $teacher): array
    {
        return ['user' => $user, 'role' => (string) $user->role, 'teacher' => $teacher];
    }

    public function test_flag_off_is_inert(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedWorld();

        $this->assertFalse(app(ScheduleConfirmService::class)->draft($group));
        $this->assertSame(0, ScheduleConfirmation::query()->count());
        Http::assertNothingSent();
    }

    public function test_draft_sends_dm_with_buttons_and_records_row(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        $this->assertTrue(app(ScheduleConfirmService::class)->draft($group));

        Http::assertSent(function ($request) use ($group): bool {
            return str_contains($request->url(), '/sendMessage')
                && $request['chat_id'] === (string) self::TEACHER_TG
                && str_contains((string) $request['reply_markup'], 'schc:confirm:'.$group->id)
                && str_contains((string) $request['reply_markup'], 'schc:edit:'.$group->id);
        });

        $row = ScheduleConfirmation::query()->sole();
        $this->assertSame(ScheduleConfirmation::STATUS_DRAFT, $row->status);
        $this->assertSame((string) self::TEACHER_TG, $row->draft_chat_id);
        $this->assertSame(64, strlen($row->schedule_text_hash));
    }

    public function test_draft_is_noop_for_same_version(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        $this->assertTrue(app(ScheduleConfirmService::class)->draft($group));
        $this->assertFalse(app(ScheduleConfirmService::class)->draft($group));

        $this->assertSame(1, ScheduleConfirmation::query()->count());
    }

    /** Явная команда «правка расписания» (force=true) шлёт черновик даже при неизменном тексте. */
    public function test_force_draft_always_resends(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);
        $service = app(ScheduleConfirmService::class);

        $this->assertTrue($service->draft($group));
        $this->assertTrue($service->draft($group, force: true));

        $this->assertSame(2, ScheduleConfirmation::query()->where('status', ScheduleConfirmation::STATUS_DRAFT)->count());
    }

    public function test_confirm_posts_to_group_and_records(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group, $user] = $this->seedWorld();
        $this->enablePilot($group);
        $service = app(ScheduleConfirmService::class);
        $service->draft($group);

        $service->confirm($group, $this->actor($user, Teacher::sole()));

        $confirmed = ScheduleConfirmation::query()->where('status', ScheduleConfirmation::STATUS_CONFIRMED)->sole();
        $this->assertNotNull($confirmed->confirmed_at);

        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return $job->kind === 'schedule_post'
                && $job->chatId === self::GROUP_CHAT;
        });
    }

    public function test_decline_records_and_sends_hint(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group, $user] = $this->seedWorld();
        $this->enablePilot($group);
        $service = app(ScheduleConfirmService::class);
        $service->draft($group);

        $service->decline($group, $this->actor($user, Teacher::sole()));

        $declined = ScheduleConfirmation::query()->where('status', ScheduleConfirmation::STATUS_DECLINED)->sole();
        $this->assertNotNull($declined->declined_at);
        // Контекст лички сохраняется: последующая команда «Отмена 14.12» должна
        // резолвиться в эту же группу, а не в черновик другой группы.
        $this->assertSame((string) self::TEACHER_TG, $declined->draft_chat_id);

        // Расписание в личке остаётся: гасим только клавиатуру, текст не правим.
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/editMessageReplyMarkup');
        });
        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), '/editMessageText');
        });
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/sendMessage') && str_contains((string) $request['text'], 'Как изменить расписание');
        });
    }

    public function test_callback_confirm_routes_to_service(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group, $user] = $this->seedWorld();
        $this->enablePilot($group);
        app(ScheduleConfirmService::class)->draft($group);

        app(ScheduleConfirmCallbackService::class)->handle([
            'id' => 'cbq-1',
            'from' => ['id' => self::TEACHER_TG],
            'data' => ScheduleConfirmService::CALLBACK_CONFIRM.$group->id,
            'message' => ['chat' => ['id' => self::TEACHER_TG], 'message_id' => 10],
        ]);

        $this->assertSame(1, ScheduleConfirmation::query()->where('status', ScheduleConfirmation::STATUS_CONFIRMED)->count());
        Queue::assertPushed(SendZapisiBotMessageJob::class, fn (SendZapisiBotMessageJob $job): bool => $job->kind === 'schedule_post');
    }

    public function test_text_command_sends_draft_and_acks(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        app(ScheduleDraftCommandService::class)->handle([
            'chat' => ['id' => self::GROUP_CHAT, 'type' => 'supergroup'],
            'from' => ['id' => self::TEACHER_TG],
            'message_id' => 77,
            'text' => 'правка расписания',
        ]);

        $this->assertSame(1, ScheduleConfirmation::query()->where('status', ScheduleConfirmation::STATUS_DRAFT)->count());
        Queue::assertPushed(SendZapisiBotMessageJob::class, fn (SendZapisiBotMessageJob $job): bool => str_contains($job->text, 'личку'));
    }

    public function test_stranger_command_is_silent(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        app(ScheduleDraftCommandService::class)->handle([
            'chat' => ['id' => self::GROUP_CHAT, 'type' => 'supergroup'],
            'from' => ['id' => 424242],
            'message_id' => 78,
            'text' => 'правка расписания',
        ]);

        $this->assertSame(0, ScheduleConfirmation::query()->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    /** MG 02-12-2026: команда отмены в ЛИЧКЕ с ботом резолвится по черновику и сдвигает цепочку. */
    public function test_dm_cancel_command_resolves_group_via_draft_and_shifts(): void
    {
        Redis::shouldReceive('set')->twice()->andReturn(true, true);
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);
        app(ScheduleConfirmService::class)->draft($group); // draft_chat_id = TEACHER_TG

        $first = Schedule::query()->where('group_id', $group->id)->orderBy('start')->first();
        $expected = $first->start->copy()->addWeek();

        app(DateAwareCancelService::class)->handle([
            'chat' => ['id' => (string) self::TEACHER_TG, 'type' => 'private'],
            'from' => ['id' => self::TEACHER_TG],
            'message_id' => 88,
            'text' => 'Отмена '.$first->start->format('d.m'),
        ]);

        $this->assertSame($expected->toDateTimeString(), $first->fresh()->start->toDateTimeString());
        Queue::assertPushed(SendZapisiBotMessageJob::class, fn (SendZapisiBotMessageJob $job): bool => str_contains($job->text, 'Цепочка сдвинута'));
    }

    /** Команда «правка расписания» в личке шлёт черновик и не дублирует анонсом в чат группы. */
    public function test_dm_draft_command_sends_draft_without_group_ack(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        app(ScheduleDraftCommandService::class)->handle([
            'chat' => ['id' => (string) self::TEACHER_TG, 'type' => 'private'],
            'from' => ['id' => self::TEACHER_TG],
            'message_id' => 89,
            'text' => 'правка расписания',
        ]);

        $this->assertSame(1, ScheduleConfirmation::query()->where('status', ScheduleConfirmation::STATUS_DRAFT)->count());
        Queue::assertNothingPushed();
    }

    /** MG 02-12-2026: после правки (Telegram-командой) уходит джоб обновлённого черновика. */
    public function test_correction_sends_updated_draft_for_confirmation(): void
    {
        Redis::shouldReceive('set')->twice()->andReturn(true, true);
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);
        app(ScheduleConfirmService::class)->draft($group);

        $first = Schedule::query()->where('group_id', $group->id)->orderBy('start')->first();

        app(DateAwareCancelService::class)->handle([
            'chat' => ['id' => (string) self::TEACHER_TG, 'type' => 'private'],
            'from' => ['id' => self::TEACHER_TG],
            'message_id' => 90,
            'text' => 'Отмена '.$first->start->format('d.m'),
        ]);

        // Сдвиг каскадом шёл через saveQuietly → обсервер не видит, джоб шлёт mover.
        Queue::assertPushed(NotifyScheduleConfirmDraft::class, fn (NotifyScheduleConfirmDraft $job): bool => $job->groupId === $group->id);
    }

    /** MG 02-12-2026: правка расписания из админки (save) уходит в джоб черновика. */
    public function test_schedule_observer_dispatches_draft_on_content_edit(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        $row = Schedule::query()->where('group_id', $group->id)->first();
        $row->title = 'Изменённый тайтл занятия';
        $row->save();

        Queue::assertPushed(NotifyScheduleConfirmDraft::class, fn (NotifyScheduleConfirmDraft $job): bool => $job->groupId === $group->id);
    }

    /** MG 02-12-2026: служебные метки (reminded_at и т.п.) не дёргают черновик. */
    public function test_schedule_observer_ignores_metadata_updates(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        $row = Schedule::query()->where('group_id', $group->id)->first();
        $row->zapisi_reminded_at = now();
        $row->save();

        Queue::assertNotPushed(NotifyScheduleConfirmDraft::class);
    }

    /** MG 02-12-2026: несколько пилот-групп → «правка расписания» в личке даёт выбор кнопками. */
    public function test_dm_draft_command_with_multiple_groups_shows_picker(): void
    {
        Redis::shouldReceive('set')->never();
        [$teacher, $course, $group, $user] = $this->seedWorld();
        $group2 = Group::create(['name' => 'Поток 2', 'telegram_chat_id' => '-100556']);
        $course->groups()->attach($group2->id);
        $this->lesson($group2->id, now()->addDays(7), 'Занятие 2 (#1, 07.12.26)');

        config()->set('services.telegram_zapisi.schedule_confirm_enabled', true);
        config()->set('services.telegram_zapisi.schedule_confirm_group_ids', [$group->id, $group2->id]);

        app(ScheduleDraftCommandService::class)->handle([
            'chat' => ['id' => (string) self::TEACHER_TG, 'type' => 'private'],
            'from' => ['id' => self::TEACHER_TG],
            'message_id' => 91,
            'text' => 'правка расписания',
        ]);

        // Пикер, а не черновик.
        $this->assertSame(0, ScheduleConfirmation::query()->count());
        Http::assertSent(function ($request) use ($group, $group2): bool {
            return str_contains($request->url(), '/sendMessage')
                && str_contains((string) $request['reply_markup'], 'schd:'.$group->id)
                && str_contains((string) $request['reply_markup'], 'schd:'.$group2->id);
        });
    }

    /** Тап по кнопке группы в пикере шлёт черновик этой группы. */
    public function test_pick_callback_sends_draft(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedWorld();
        $this->enablePilot($group);

        app(ScheduleConfirmCallbackService::class)->handle([
            'id' => 'cbq-2',
            'from' => ['id' => self::TEACHER_TG],
            'data' => ScheduleConfirmService::CALLBACK_PICK.$group->id,
            'message' => ['chat' => ['id' => self::TEACHER_TG], 'message_id' => 11],
        ]);

        $this->assertSame(1, ScheduleConfirmation::query()->where('status', ScheduleConfirmation::STATUS_DRAFT)->count());
        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/editMessageText')
                && str_contains((string) $request['text'], 'отправлен ниже');
        });
    }
}
