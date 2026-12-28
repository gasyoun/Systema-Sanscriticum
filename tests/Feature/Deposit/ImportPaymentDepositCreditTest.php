<?php

declare(strict_types=1);

namespace Tests\Feature\Deposit;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\PaymentImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportPaymentDepositCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_keeps_the_course_deposit_for_the_next_purchase(): void
    {
        [$course, $student, $deposit, $tariff] = $this->courseWithDeposit();

        $path = $this->csv(["{$student->name},6000"]);
        try {
            $stats = app(PaymentImportService::class)->import(
                $path,
                $course,
                ['user' => 'A', 'amount' => 'B'],
                'name',
            );
        } finally {
            @unlink($path);
        }

        $imported = Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'full')
            ->firstOrFail();

        $this->assertSame(1, $stats['inserted']);
        $this->assertNotNull($imported->deposit_credit_applied);
        $this->assertSame('0.00', $imported->deposit_credit_applied);
        $this->assertDepositUntouched($deposit);
        $this->assertSame(2000.0, $tariff->prepaidCreditForUser($student));
    }

    public function test_returning_an_imported_payment_to_paid_does_not_burn_the_deposit(): void
    {
        [$course, $student, $deposit, $tariff] = $this->courseWithDeposit();
        $foreign = Payment::create([
            'user_id' => $student->id,
            'course_id' => Course::factory()->create()->id,
            'amount' => 1500,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        $path = $this->csv(["{$student->name},6000"]);
        try {
            app(PaymentImportService::class)->import(
                $path,
                $course,
                ['user' => 'A', 'amount' => 'B'],
                'name',
            );
        } finally {
            @unlink($path);
        }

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

    public function test_multi_block_import_stamps_each_split_row(): void
    {
        [$course, $student, $deposit] = $this->courseWithDeposit();

        $path = $this->csvPath([
            'Студент,Сумма,С,По',
            "{$student->name},4000,1,2",
        ]);

        try {
            $stats = app(PaymentImportService::class)->import(
                $path,
                $course,
                ['user' => 'A', 'amount' => 'B', 'start_block' => 'C', 'end_block' => 'D'],
                'name',
            );
        } finally {
            @unlink($path);
        }

        $rows = Payment::query()
            ->where('user_id', $student->id)
            ->where('course_id', $course->id)
            ->where('tariff', 'like', 'block_%')
            ->orderBy('tariff')
            ->get();

        $this->assertSame(2, $stats['inserted']);
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('0.00', $row->deposit_credit_applied);
            $row->update(['status' => 'canceled']);
            $row->update(['status' => 'paid']);
        }

        $this->assertDepositUntouched($deposit);
    }

    public function test_repeat_import_does_not_rewrite_an_older_null_marker(): void
    {
        [$course, $student, $deposit] = $this->courseWithDeposit();
        $paidAt = now()->startOfSecond();

        $historical = Payment::withoutEvents(function () use ($student, $course, $paidAt): Payment {
            $payment = new Payment([
                'user_id' => $student->id,
                'course_id' => $course->id,
                'amount' => 6000,
                'tariff' => 'full',
                'status' => 'paid',
                'transaction_id' => 'Импорт через админку',
            ]);
            $payment->created_at = $paidAt;
            $payment->updated_at = $paidAt;
            $payment->first_paid_at = $paidAt;
            $payment->received_account = Payment::RECEIVED_SCHOOL;
            $payment->save();

            return $payment;
        });

        $path = $this->csvPath([
            'Студент,Сумма,Дата',
            "{$student->name},6000,{$paidAt->format('Y-m-d H:i:s')}",
        ]);

        try {
            $stats = app(PaymentImportService::class)->import(
                $path,
                $course,
                ['user' => 'A', 'amount' => 'B', 'date' => 'C'],
                'name',
            );
        } finally {
            @unlink($path);
        }

        $historical->refresh();
        $this->assertSame(0, $stats['inserted']);
        $this->assertSame(1, $stats['duplicates']);
        $this->assertNull($historical->deposit_credit_applied);
        $this->assertSame(1, Payment::query()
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
        $group = Group::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        $course->groups()->attach($group);
        $student = User::factory()->create(['name' => 'Импорт Бронь '.uniqid()]);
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

    private function assertDepositUntouched(Payment $deposit): void
    {
        $deposit->refresh();
        $this->assertNull($deposit->consumed_amount);
        $this->assertNull($deposit->deposit_consumed_at);
    }

    /**
     * @param  list<string>  $rows
     */
    private function csv(array $rows): string
    {
        return $this->csvPath(array_merge(['Студент,Сумма'], $rows));
    }

    /**
     * @param  list<string>  $lines
     */
    private function csvPath(array $lines): string
    {
        $path = sys_get_temp_dir().'/import-deposit-'.uniqid('', true).'.csv';
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
