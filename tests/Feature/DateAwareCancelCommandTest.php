<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Telegram\DateAwareCancelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * H4253 + MG 01-12-2026: датированная отмена.
 *
 *  - «Отмена 07.12» и «Отмена 07.12 и 14.12» СДВИГАЮТ цепочку: занятие и все
 *    последующие уезжают на +7 дней за каждую названную дату (поток сохраняет
 *    число занятий) — как reply-команда «Отмена занятия», но планируется заранее;
 *  - «Снять 07.12» (или «Отмена 07.12 без сдвига») УБИРАЕТ день без сдвига:
 *    строка мягко удаляется, календарь стоит, поток становится короче.
 *
 * teacher-роль — только свои группы; staff — любые; повторы гасятся.
 */
class DateAwareCancelCommandTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '-100777';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function seedTeacherWorld(): array
    {
        $teacher = Teacher::create(['name' => 'Препод Свой']);
        $course = Course::create(['title' => 'Курс', 'slug' => 'crs-'.substr(md5(uniqid('', true)), 0, 10), 'teacher_id' => $teacher->id]);
        $group = Group::create(['name' => 'Своя группа', 'telegram_chat_id' => self::CHAT_ID]);
        $course->groups()->attach($group->id);
        User::create([
            'name' => 'Препод',
            'email' => 'own@example.test',
            'password' => bcrypt('secret123'),
            'role' => 'teacher',
            'teacher_id' => $teacher->id,
            'telegram_id' => 1001,
        ]);

        return [$teacher, $course, $group];
    }

    private function scheduleAt(string $date, string $title, ?int $groupId = null): Schedule
    {
        return Schedule::create([
            'title' => $title,
            'start' => $date.' 20:00:00',
            'end' => $date.' 21:00:00',
            'group_id' => $groupId,
            'link' => 'https://zoom.us/j/x',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function message(string $text, array $overrides = []): array
    {
        return array_merge([
            'chat' => ['id' => self::CHAT_ID, 'type' => 'supergroup'],
            'message_id' => 901,
            'from' => ['id' => 1001],
            'text' => $text,
        ], $overrides);
    }

    /** Дата начала строки после сдвига на $weeks недель. */
    private function expectShifted(Schedule $row, int $weeks): string
    {
        return Carbon::parse($row->start->toDateString().' 20:00:00')->addWeeks($weeks)->toDateTimeString();
    }

    /** MG 01-12-2026: две названные даты = две пропущенные недели, цепочка уезжает целиком. */
    public function test_dated_cancel_shifts_chain_by_named_weeks(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $d1 = now()->addDays(10)->format('Y-m-d');
        $d2 = now()->addDays(20)->format('Y-m-d');
        $between = now()->addDays(17)->format('Y-m-d');

        $first = $this->scheduleAt($d1, 'Занятие А', $group->id);
        $middle = $this->scheduleAt($between, 'Занятие Б', $group->id);
        $second = $this->scheduleAt($d2, 'Занятие В', $group->id);

        app(DateAwareCancelService::class)->handle($this->message(
            'Отмена '.$first->start->format('d.m').' и '.$second->start->format('d.m')
        ));

        // Ничего не удалено: все три строки живы, каждая уехала на 2 недели.
        $this->assertFalse($first->fresh()->trashed());
        $this->assertFalse($middle->fresh()->trashed());
        $this->assertFalse($second->fresh()->trashed());
        $this->assertSame($this->expectShifted($first, 2), $first->fresh()->start->toDateTimeString());
        $this->assertSame($this->expectShifted($middle, 2), $middle->fresh()->start->toDateTimeString());
        $this->assertSame($this->expectShifted($second, 2), $second->fresh()->start->toDateTimeString());

        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return str_contains($job->text, 'Цепочка сдвинута на 2 недели')
                && str_contains($job->text, 'Следующее занятие');
        });
    }

    /** Одна дата — ровно одна неделя, и подтверждение говорит «1 неделю». */
    public function test_single_dated_cancel_shifts_one_week(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $first = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие А', $group->id);
        $next = $this->scheduleAt(now()->addDays(17)->format('Y-m-d'), 'Занятие Б', $group->id);

        app(DateAwareCancelService::class)->handle($this->message('Отмена '.$first->start->format('d.m')));

        $this->assertSame($this->expectShifted($first, 1), $first->fresh()->start->toDateTimeString());
        $this->assertSame($this->expectShifted($next, 1), $next->fresh()->start->toDateTimeString());
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return str_contains($job->text, 'Цепочка сдвинута на 1 неделю');
        });
    }

    /** «Снять 07.12» — день уходит без сдвига, остальные даты стоят на месте. */
    public function test_snyat_removes_row_without_shift(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $first = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие А', $group->id);
        $later = $this->scheduleAt(now()->addDays(17)->format('Y-m-d'), 'Занятие Б', $group->id);

        app(DateAwareCancelService::class)->handle($this->message('Снять '.$first->start->format('d.m')));

        $this->assertTrue($first->fresh()->trashed());
        $this->assertFalse($later->fresh()->trashed());
        $this->assertSame($this->expectShifted($later, 0), $later->fresh()->start->toDateTimeString());
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return str_contains($job->text, 'Занятия отменены');
        });
    }

    /** Явный маркер «без сдвига» на глаголе «Отмена» — тоже мягкое удаление. */
    public function test_bez_sdviga_marker_removes_row(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $row = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие', $group->id);

        app(DateAwareCancelService::class)->handle($this->message(
            'Отмена '.$row->start->format('d.m').' без сдвига'
        ));

        $this->assertTrue($row->fresh()->trashed());
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return str_contains($job->text, 'Занятия отменены');
        });
    }

    /** MG 08-09: подтверждение удаления несёт «N-е из M», последнее занятие и причину. */
    public function test_dated_removal_notice_reports_next_last_and_reason(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $d1 = now()->addDays(10)->format('Y-m-d');
        $first = $this->scheduleAt($d1, 'Занятие А (#5, 01.09.26)', $group->id);
        $second = $this->scheduleAt(now()->addDays(17)->format('Y-m-d'), 'Занятие Б (#6, 08.09.26)', $group->id);
        $this->scheduleAt(now()->addDays(24)->format('Y-m-d'), 'Занятие В (#7, 15.09.26)', $group->id);

        app(DateAwareCancelService::class)->handle($this->message(
            'Снять '.$first->start->format('d.m').' — гос. каникулы'
        ));

        $this->assertTrue($first->fresh()->trashed());
        $this->assertFalse($second->fresh()->trashed());

        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return str_contains($job->text, 'Занятия отменены (гос. каникулы)')
                && str_contains($job->text, 'Следующее занятие')
                && str_contains($job->text, '6-е из 7')
                && str_contains($job->text, 'Последнее, 7-е занятие пройдет');
        });
    }

    /** MG 08-09: «Отмена: 08.09» — двоеточие-префикс перед датами, причины нет. */
    public function test_colon_prefix_before_dates_adds_no_reason(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();
        $row = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие', $group->id);

        app(DateAwareCancelService::class)->handle($this->message(
            'Отмена: '.$row->start->format('d.m')
        ));

        $this->assertSame($this->expectShifted($row, 1), $row->fresh()->start->toDateTimeString());
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            // Заголовок закрывается сразу после числа недель — причины в скобках нет.
            return str_contains($job->text, 'Цепочка сдвинута на 1 неделю</b>');
        });
    }

    /** MG 08-09: убрали последнее занятие потока — честная строка «больше нет». */
    public function test_remove_last_remaining_lesson_says_series_ended(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $last = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие (#5, 01.09.26)', $group->id);
        // Прошедшая строка осталась в истории — будущего после удаления нет.
        $this->scheduleAt(now()->subDays(4)->format('Y-m-d'), 'Занятие (#4, 25.08.26)', $group->id);

        app(DateAwareCancelService::class)->handle($this->message('Снять '.$last->start->format('d.m')));

        $this->assertTrue($last->fresh()->trashed());
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job): bool {
            return str_contains($job->text, 'Запланированных занятий в этом потоке больше нет');
        });
    }

    public function test_teacher_cannot_cancel_foreign_group(): void
    {
        Redis::shouldReceive('set')->never();
        $this->seedTeacherWorld();

        // Чужой группе — свой chat id: матч чата ведёт в ЕЁ чат, а преподаватель
        // ею не руководит. (Один chat_id на две группы сделал бы матч недетерминированным.)
        $foreign = Group::create(['name' => 'Чужая группа', 'telegram_chat_id' => '-100888']);
        $row = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Чужое занятие', $foreign->id);

        app(DateAwareCancelService::class)->handle($this->message(
            'Отмена '.$row->start->format('d.m'),
            ['chat' => ['id' => '-100888', 'type' => 'supergroup']]
        ));

        $this->assertFalse($row->fresh()->trashed());
        $this->assertSame($this->expectShifted($row, 0), $row->fresh()->start->toDateTimeString());
        Queue::assertNothingPushed();
    }

    public function test_unknown_sender_is_silent(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedTeacherWorld();
        $row = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие', $group->id);

        app(DateAwareCancelService::class)->handle($this->message(
            'Отмена '.$row->start->format('d.m'),
            ['from' => ['id' => 4242]]
        ));

        $this->assertSame($this->expectShifted($row, 0), $row->fresh()->start->toDateTimeString());
        Queue::assertNothingPushed();
    }

    public function test_past_date_goes_to_missing_and_is_not_deleted(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $past = now()->subDays(3);
        $row = Schedule::create([
            'title' => 'Прошедшее',
            'start' => $past->format('Y-m-d').' 20:00:00',
            'end' => $past->format('Y-m-d').' 21:00:00',
            'group_id' => $group->id,
        ]);

        app(DateAwareCancelService::class)->handle($this->message('Отмена '.$row->start->format('d.m')));

        $this->assertFalse($row->fresh()->trashed());
        $this->assertSame($row->start->toDateTimeString(), $row->fresh()->start->toDateTimeString());
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }

    /** Часть дат не нашлась: сдвигаем на число НАЙДЕННЫХ недель и перечисляем пропуски. */
    public function test_shift_uses_only_resolved_dates_and_reports_missing(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        [, , $group] = $this->seedTeacherWorld();

        $found = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие А', $group->id);
        $missingDate = Carbon::parse(now()->addDays(20)->format('Y-m-d'));

        app(DateAwareCancelService::class)->handle($this->message(
            'Отмена '.$found->start->format('d.m').' и '.$missingDate->format('d.m')
        ));

        // Одна найденная дата = одна неделя, а не две.
        $this->assertSame($this->expectShifted($found, 1), $found->fresh()->start->toDateTimeString());
        Queue::assertPushed(SendZapisiBotMessageJob::class, function (SendZapisiBotMessageJob $job) use ($missingDate): bool {
            return str_contains($job->text, 'не нашлось')
                && str_contains($job->text, $missingDate->format('d.m.Y'));
        });
    }

    public function test_duplicate_message_suppressed(): void
    {
        Redis::shouldReceive('set')->twice()->andReturn(true, false);
        [, , $group] = $this->seedTeacherWorld();
        $row = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие', $group->id);
        $text = 'Отмена '.$row->start->format('d.m');

        app(DateAwareCancelService::class)->handle($this->message($text));
        app(DateAwareCancelService::class)->handle($this->message($text));

        // Второй заход не сдвинул цепочку ещё раз.
        $this->assertSame($this->expectShifted($row, 1), $row->fresh()->start->toDateTimeString());
        Queue::assertPushed(SendZapisiBotMessageJob::class, 1);
    }

    public function test_plain_cancel_word_without_dates_is_ignored(): void
    {
        Redis::shouldReceive('set')->never();
        [, , $group] = $this->seedTeacherWorld();
        $row = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие', $group->id);

        app(DateAwareCancelService::class)->handle($this->message('Отмена занятия'));

        $this->assertSame($this->expectShifted($row, 0), $row->fresh()->start->toDateTimeString());
        Queue::assertNothingPushed();
    }

    public function test_admin_can_cancel_any_group(): void
    {
        Redis::shouldReceive('set')->once()->andReturn(true);
        $this->seedTeacherWorld();
        User::create([
            'name' => 'Менеджер',
            'email' => 'mgr@example.test',
            'password' => bcrypt('secret123'),
            'role' => 'manager',
            'telegram_id' => 1002,
        ]);

        $row = $this->scheduleAt(now()->addDays(10)->format('Y-m-d'), 'Занятие', Group::first()->id);

        app(DateAwareCancelService::class)->handle($this->message(
            'Отменяю '.$row->start->format('d.m'),
            ['from' => ['id' => 1002]]
        ));

        $this->assertSame($this->expectShifted($row, 1), $row->fresh()->start->toDateTimeString());
    }
}
