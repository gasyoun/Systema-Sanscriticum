<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Services\Support\SupportReplyService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Волна напоминаний должникам из личного аккаунта (debts:dm-wave).
 *
 * Тесты держат четыре обещания, каждое из которых стоило бы денег или доверия:
 *  1. без --apply ничего не ставится в очередь (сухой прогон — дефолт);
 *  2. без DEBTS_DM_WAVE_ENABLED --apply отказывается работать;
 *  3. второй прогон не повторяет первый (журнал), а оплативший выпадает;
 *  4. потолок за прогон соблюдается — это и есть «10 в час».
 *
 * Сам queueing проверяется моком SupportReplyService: создание pending-строки
 * и её доставка живут в support-контуре и покрыты там; здесь важна логика
 * волны, а не транспорт MadelineProto.
 */
class DebtDmWaveTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private string $cohort;

    private string $state;

    protected function setUp(): void
    {
        parent::setUp();

        $this->course = Course::factory()->create([
            'is_active' => true,
            'slug' => 'wave-course',
            'title' => 'Курс А',
        ]);

        // Блок 1 прошёл и оплачен, блок 2 идёт и не оплачен → долг = блок 2.
        CourseBlock::factory()->for($this->course)
            ->withDates(now()->subDays(60), now()->subDays(30))
            ->create(['number' => 1]);
        CourseBlock::factory()->for($this->course)->current()->create(['number' => 2]);
        Tariff::create([
            'course_id' => $this->course->id,
            'title' => 'Блок 2',
            'type' => 'block',
            'tariff' => 'block_2',
            'block_number' => 2,
            'price' => 5000,
            'is_active' => true,
        ]);

        $this->cohort = storage_path('app/testing/wave-cohort.csv');
        $this->state = storage_path('app/testing/wave-state.json');
        @mkdir(dirname($this->cohort), 0775, true);
        @unlink($this->cohort);
        @unlink($this->state);

        config([
            'debts_dm.enabled' => true,
            'debts_dm.cohort_path' => $this->cohort,
            'debts_dm.state_path' => $this->state,
            'debts_dm.per_run' => 10,
            'debts_dm.link' => 'https://example.test/dvaram',
            'debts_dm.template' => '{name}|{course}|{blocks}|{debts}|{amount}|{link}',
            'debts_dm.closed_template' => '{name}|{blocks}|{debts}|{amount}|{link}',
        ]);
    }

    /** Должник «не продлил»: платил за блок 1, блок 2 не оплачен. */
    private function makeDebtor(bool $payCurrentBlock = false): User
    {
        $user = User::factory()->create(['name' => 'Тестовый Должник']);
        $group = Group::create(['name' => 'Волна '.fake()->unique()->numberBetween(1, 99999)]);
        $this->course->groups()->attach($group->id);
        $user->groups()->attach($group->id);

        Payment::create([
            'user_id' => $user->id,
            'course_id' => $this->course->id,
            'amount' => 5000,
            'tariff' => 'block_1',
            'start_block' => 1,
            'end_block' => 1,
            'status' => 'paid',
            'is_conditional' => false,
        ]);

        if ($payCurrentBlock) {
            Payment::create([
                'user_id' => $user->id,
                'course_id' => $this->course->id,
                'amount' => 5000,
                'tariff' => 'block_2',
                'start_block' => 2,
                'end_block' => 2,
                'status' => 'paid',
                'is_conditional' => false,
            ]);
        }

        return $user;
    }

    /** @param list<array{0:int,1:int|null}> $rows */
    private function writeCohort(array $rows): void
    {
        $csv = "uid,cid\n";
        foreach ($rows as [$uid, $cid]) {
            $csv .= $uid.','.($cid ?? '')."\n";
        }
        file_put_contents($this->cohort, $csv);
    }

    /** @var list<array{uid:int, text:string}> */
    private array $sent = [];

    /** Мок транспорта: считает постановки, запоминает текст, отдаёт pending-строку. */
    private function fakeQueue(int $times = 1): void
    {
        $this->sent = [];

        $this->mock(SupportReplyService::class, function (MockInterface $mock) use ($times): void {
            $message = new TelegramSupportMessage;
            $message->id = 4242;

            $mock->shouldReceive('queueAutomatedDm')
                ->times($times)
                ->andReturnUsing(function (User $user, string $text) use ($message): TelegramSupportMessage {
                    $this->sent[] = ['uid' => $user->id, 'text' => $text];

                    return $message;
                });
        });
    }

    /** @test */
    public function it_queues_nothing_without_apply(): void
    {
        $user = $this->makeDebtor();
        $this->writeCohort([[$user->id, $this->course->id]]);

        // Ни одного вызова транспорта в сухом прогоне.
        $this->mock(SupportReplyService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('queueAutomatedDm');
        });

        $this->artisan('debts:dm-wave')->assertSuccessful();

        $this->assertFileDoesNotExist($this->state);
    }

    /** @test */
    public function it_refuses_apply_when_flag_is_off(): void
    {
        config(['debts_dm.enabled' => false]);
        $user = $this->makeDebtor();
        $this->writeCohort([[$user->id, $this->course->id]]);

        $this->mock(SupportReplyService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('queueAutomatedDm');
        });

        $this->artisan('debts:dm-wave --apply')->assertFailed();

        $this->assertFileDoesNotExist($this->state);
    }

    /** @test */
    public function it_queues_once_and_is_idempotent(): void
    {
        $user = $this->makeDebtor();
        $this->writeCohort([[$user->id, $this->course->id]]);
        $this->fakeQueue(1);

        $this->artisan('debts:dm-wave --apply')->assertSuccessful();
        $this->artisan('debts:dm-wave --apply')->assertSuccessful();

        $state = json_decode((string) file_get_contents($this->state), true);
        $this->assertIsArray($state);
        $this->assertSame('queued', $state[$user->id.':'.$this->course->id]['status'] ?? null);
        $this->assertSame(4242, $state[$user->id.':'.$this->course->id]['message_id'] ?? null);

        // Текст персонализирован: название курса и сумма долга на месте.
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Курс А', $this->sent[0]['text']);
        $this->assertStringContainsString('5 000', $this->sent[0]['text']);
    }

    /** @test */
    public function it_sends_one_message_per_student_with_all_courses(): void
    {
        $user = $this->makeDebtor();

        // Второй курс того же студента: блок 1 оплачен, блок 2 идёт без оплаты.
        $second = Course::factory()->create([
            'is_active' => true,
            'slug' => 'wave-course-b',
            'title' => 'Курс Б',
        ]);
        CourseBlock::factory()->for($second)->withDates(now()->subDays(60), now()->subDays(30))->create(['number' => 1]);
        CourseBlock::factory()->for($second)->current()->create(['number' => 2]);
        Tariff::create([
            'course_id' => $second->id,
            'title' => 'Блок 2',
            'type' => 'block',
            'tariff' => 'block_2',
            'block_number' => 2,
            'price' => 5000,
            'is_active' => true,
        ]);
        $group = Group::create(['name' => 'Волна Б '.fake()->unique()->numberBetween(1, 99999)]);
        $second->groups()->attach($group->id);
        $user->groups()->attach($group->id);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $second->id,
            'amount' => 5000,
            'tariff' => 'block_1',
            'start_block' => 1,
            'end_block' => 1,
            'status' => 'paid',
            'is_conditional' => false,
        ]);

        // Когорта без cid = «все курсы этого студента».
        $this->writeCohort([[$user->id, null]]);
        $this->fakeQueue(1);

        $this->artisan('debts:dm-wave --apply')->assertSuccessful();

        $this->assertCount(1, $this->sent, 'два долга — одно сообщение, не два');
        $this->assertStringContainsString('Курс А', $this->sent[0]['text']);
        $this->assertStringContainsString('Курс Б', $this->sent[0]['text']);
        $this->assertStringContainsString('10 000', $this->sent[0]['text']);
    }

    /** @test */
    public function it_skips_a_debtor_who_already_paid(): void
    {
        $user = $this->makeDebtor(payCurrentBlock: true);
        $this->writeCohort([[$user->id, $this->course->id]]);

        $this->mock(SupportReplyService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('queueAutomatedDm');
        });

        $this->artisan('debts:dm-wave --apply')->assertSuccessful();

        $state = json_decode((string) file_get_contents($this->state), true);
        $this->assertSame('no_debt', $state[$user->id.':'.$this->course->id]['status'] ?? null);
    }

    /** @test */
    public function it_respects_the_per_run_limit(): void
    {
        $first = $this->makeDebtor();
        $second = $this->makeDebtor();
        $this->writeCohort([[$first->id, $this->course->id], [$second->id, $this->course->id]]);
        $this->fakeQueue(1);

        $this->artisan('debts:dm-wave --apply --limit=1')->assertSuccessful();

        $state = json_decode((string) file_get_contents($this->state), true);
        $this->assertCount(1, (array) $state);
    }

    /**
     * Завершённый курс: кабинет долга не видит (нет текущего блока), поэтому
     * mode=checkout берёт админский расчёт и публичные ссылки на тарифы.
     *
     * @test
     */
    public function it_sends_checkout_links_for_a_finished_course(): void
    {
        $closed = Course::factory()->create([
            'is_active' => true,
            'slug' => 'wave-closed',
            'title' => 'Курс Закрытый',
        ]);
        CourseBlock::factory()->for($closed)->withDates(now()->subDays(120), now()->subDays(90))->create(['number' => 1]);
        CourseBlock::factory()->for($closed)->withDates(now()->subDays(60), now()->subDays(30))->create(['number' => 2]);
        Tariff::create([
            'course_id' => $closed->id,
            'title' => 'Блок 2',
            'type' => 'block',
            'tariff' => 'block_2',
            'block_number' => 2,
            'price' => 5000,
            'is_active' => true,
        ]);

        $user = User::factory()->create(['name' => 'Ушедший Студент']);
        $group = Group::create(['name' => 'Волна З '.fake()->unique()->numberBetween(1, 99999)]);
        $closed->groups()->attach($group->id);
        $user->groups()->attach($group->id);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $closed->id,
            'amount' => 5000,
            'tariff' => 'block_1',
            'start_block' => 1,
            'end_block' => 1,
            'status' => 'paid',
            'is_conditional' => false,
        ]);

        // Кабинетный режим на этом же человеке ничего не найдёт — в этом и причина режима.
        file_put_contents($this->cohort, "uid,cid,mode\n{$user->id},{$closed->id},cabinet\n");
        $this->fakeQueue(0);
        $this->artisan('debts:dm-wave --apply')->assertSuccessful();
        $this->assertCount(0, $this->sent);

        @unlink($this->state);

        // Режим checkout — админский долг + ссылка на тариф.
        file_put_contents($this->cohort, "uid,cid,mode\n{$user->id},{$closed->id},checkout\n");
        $this->fakeQueue(1);
        $this->artisan('debts:dm-wave --apply')->assertSuccessful();

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('/checkout/', $this->sent[0]['text']);
        $this->assertStringContainsString('5 000', $this->sent[0]['text']);
        $this->assertStringContainsString('Курс Закрытый', $this->sent[0]['text']);
    }

    /**
     * Выключенная волна не должна стоять в расписании: иначе часовой прогон
     * `--apply` отказывал бы (exit 1) и `onFailure` каждые 60 минут звал бы
     * админов на ложную тревогу.
     *
     * @test
     */
    public function it_is_not_scheduled_while_disabled(): void
    {
        config(['debts_dm.enabled' => false]);

        $this->assertStringNotContainsString('debts:dm-wave', $this->scheduledCommands());
    }

    /**
     * @test
     */
    public function it_is_scheduled_once_enabled(): void
    {
        config(['debts_dm.enabled' => true]);

        $this->assertStringContainsString('debts:dm-wave', $this->scheduledCommands());
    }

    /** Все команды, реально стоящие в расписании этого процесса. */
    private function scheduledCommands(): string
    {
        $schedule = app(Schedule::class);

        return collect($schedule->events())
            ->map(static fn ($event): string => (string) ($event->command ?? ''))
            ->implode("\n");
    }
}
