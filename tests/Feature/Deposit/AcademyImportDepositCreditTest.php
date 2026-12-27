<?php

declare(strict_types=1);

namespace Tests\Feature\Deposit;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AcademyImportDepositCreditTest extends TestCase
{
    use RefreshDatabase;

    private string $originalStoragePath = '';

    private string $isolatedStoragePath = '';

    private ?string $realImportHash = null;

    private bool $realImportExisted = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalStoragePath = storage_path();
        $realImport = $this->originalStoragePath.'/app/imports/payments.csv';
        $this->realImportExisted = is_file($realImport);
        $this->realImportHash = $this->realImportExisted ? hash_file('sha256', $realImport) : null;

        $this->isolatedStoragePath = sys_get_temp_dir().'/academy-import-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->isolatedStoragePath.'/app/imports');
        $this->app->useStoragePath($this->isolatedStoragePath);
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->originalStoragePath);
        File::deleteDirectory($this->isolatedStoragePath);

        $realImport = $this->originalStoragePath.'/app/imports/payments.csv';
        $realHash = is_file($realImport) ? hash_file('sha256', $realImport) : null;
        $this->assertSame($this->realImportExisted, is_file($realImport));
        $this->assertSame($this->realImportHash, $realHash);

        parent::tearDown();
    }

    public function test_academy_import_keeps_the_course_deposit_for_the_next_purchase(): void
    {
        [$course, $student, $deposit, $tariff] = $this->courseWithDeposit();

        $this->importPayments([
            "1,{$student->name},{$course->title},0,0,6000,2026-01-15,,Записался,",
        ]);

        $imported = Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'full')
            ->firstOrFail();

        $this->assertSame('0.00', $imported->deposit_credit_applied);
        $this->assertDepositUntouched($deposit);
        $this->assertSame(2000.0, $tariff->prepaidCreditForUser($student));
    }

    public function test_returning_an_academy_import_to_paid_does_not_burn_the_deposit(): void
    {
        [$course, $student, $deposit, $tariff] = $this->courseWithDeposit();
        $foreign = Payment::create([
            'user_id' => $student->id,
            'course_id' => Course::factory()->create()->id,
            'amount' => 1500,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        $this->importPayments([
            "1,{$student->name},{$course->title},0,0,6000,2026-01-15,,Записался,",
        ]);

        $imported = Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'full')
            ->firstOrFail();

        $imported->update(['status' => 'canceled']);
        $imported->update(['status' => 'paid']);

        $imported->refresh();
        $this->assertSame('0.00', $imported->deposit_credit_applied);
        $this->assertDepositUntouched($deposit);
        $this->assertDepositUntouched($foreign);
        $this->assertSame(2000.0, $tariff->prepaidCreditForUser($student));
    }

    public function test_expense_and_payment_in_one_batch_keep_the_deposit(): void
    {
        [$course, $student, $deposit] = $this->courseWithDeposit();

        $this->importPayments([
            "1,{$student->name},{$course->title},0,0,-500,2026-01-15,,Расход,",
            "2,{$student->name},{$course->title},0,0,6000,2026-01-16,,Записался,",
        ]);

        $imported = Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'full')
            ->firstOrFail();
        $expense = Payment::query()->where('tariff', 'Расход')->firstOrFail();

        $this->assertSame('0.00', $imported->deposit_credit_applied);
        $this->assertSame('0.00', $expense->deposit_credit_applied);
        $this->assertDepositUntouched($deposit);
    }

    public function test_multi_block_academy_import_stamps_each_split_row(): void
    {
        [$course, $student, $deposit] = $this->courseWithDeposit();

        $this->importPayments([
            "1,{$student->name},{$course->title},1,2,4000,2026-01-16,,Записался,",
        ]);

        $rows = Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'like', 'block_%')
            ->orderBy('tariff')
            ->get();

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('0.00', $row->deposit_credit_applied);
            $row->update(['status' => 'canceled']);
            $row->update(['status' => 'paid']);
        }

        $this->assertDepositUntouched($deposit);
    }

    public function test_repeated_academy_import_does_not_rewrite_an_older_null_marker(): void
    {
        [$course, $student, $deposit] = $this->courseWithDeposit();
        $oldId = Payment::withoutEvents(fn () => Payment::query()->insertGetId([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 6000,
            'tariff' => 'full',
            'status' => 'paid',
            'created_at' => '2026-01-15 00:00:00',
            'updated_at' => '2026-01-15 00:00:00',
            'deposit_credit_applied' => null,
        ]));
        $old = Payment::query()->findOrFail($oldId);
        $this->assertNull($old->deposit_credit_applied);

        $this->importPayments([
            "1,{$student->name},{$course->title},0,0,6000,2026-01-15,,Записался,",
        ]);

        $old->refresh();
        $this->assertNull($old->deposit_credit_applied);
        $this->assertSame(1, Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'full')
            ->count());
        $this->assertDepositUntouched($deposit);
    }

    public function test_academy_import_dry_run_writes_no_payment(): void
    {
        [$course, $student, $deposit] = $this->courseWithDeposit();

        $this->importPayments([
            "1,{$student->name},{$course->title},0,0,6000,2026-01-15,,Записался,",
        ], true);

        $this->assertSame(0, Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'full')
            ->count());
        $this->assertDepositUntouched($deposit);
    }

    /**
     * @return array{0: Course, 1: User, 2: Payment, 3: Tariff}
     */
    private function courseWithDeposit(): array
    {
        $course = Course::factory()->create([
            'title' => 'Курс академии '.uniqid(),
            'is_active' => true,
        ]);
        $group = Group::factory()->create(['name' => $course->title]);
        $course->groups()->attach($group);
        $student = User::factory()->create(['name' => 'Студент академии '.uniqid()]);
        $deposit = Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 2000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);
        $tariff = Tariff::factory()->for($course)->create([
            'price' => 8000,
            'is_active' => true,
        ]);

        return [$course, $student, $deposit, $tariff];
    }

    /**
     * @param  list<string>  $rows
     */
    private function importPayments(array $rows, bool $dryRun = false): void
    {
        $dir = storage_path('app/imports');
        File::ensureDirectoryExists($dir);
        $path = $dir.'/payments.csv';
        file_put_contents($path, implode("\n", array_merge(
            ['id,student,course,start,end,amount,date,x,status,note'],
            $rows,
        ))."\n");

        $this->artisan('import:academy')
            ->expectsChoice('Что будем импортировать сейчас?', '5. Оплаты и Доступы', [
                '1. Преподаватели (готово)',
                '2. Курсы, Тарифы и Группы (готово)',
                '3. Блоки (пока пропустим)',
                '4. Студенты (готово)',
                '5. Оплаты и Доступы',
                'Выход',
            ])
            ->expectsConfirmation('Запустить в режиме предпросмотра (ничего не записать, только показать что будет)?', $dryRun ? 'yes' : 'no')
            ->assertExitCode(0);
    }

    private function assertDepositUntouched(Payment $deposit): void
    {
        $deposit->refresh();
        $this->assertNull($deposit->consumed_amount);
        $this->assertNull($deposit->deposit_consumed_at);
    }
}
