<?php

declare(strict_types=1);

namespace Tests\Feature\Deposit;

use App\Mail\PurchaseConfirmationMail;
use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\BlockAccessMaterializer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AccessSiblingDepositCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_range_payment_stamps_siblings_and_leaves_the_deposit(): void
    {
        [$course, $student, $deposit, $primary] = $this->paidRangeWithDeposit();

        $siblings = Payment::query()
            ->where('transaction_id', BlockAccessMaterializer::GRANT_PREFIX.$primary->id)
            ->get();

        $this->assertCount(1, $siblings);
        $sibling = $siblings->first();
        $this->assertSame($student->id, $sibling->user_id);
        $this->assertSame($course->id, $sibling->course_id);
        $this->assertSame('block_2', $sibling->tariff);
        $this->assertSame(0.0, (float) $sibling->amount);
        $this->assertSame('0.00', $sibling->deposit_credit_applied);
        $this->assertDepositUntouched($deposit);
        $this->assertSame(2000.0, $this->tariffFor($course)->prepaidCreditForUser($student));
    }

    public function test_returning_a_sibling_to_paid_does_not_burn_the_deposit(): void
    {
        [$course, $student, $deposit, $primary] = $this->paidRangeWithDeposit();
        $sibling = Payment::query()
            ->where('transaction_id', BlockAccessMaterializer::GRANT_PREFIX.$primary->id)
            ->firstOrFail();

        $sibling->update(['status' => 'canceled']);
        $sibling->update(['status' => 'paid']);

        $this->assertDepositUntouched($deposit);
        $this->assertSame(2000.0, $this->tariffFor($course)->prepaidCreditForUser($student));
    }

    public function test_sibling_repay_leaves_a_partial_deposit_and_sends_no_second_receipt(): void
    {
        Mail::fake();
        [$course, $student, $deposit, $primary] = $this->paidRangeWithPartialDeposit();
        $sibling = Payment::query()
            ->where('transaction_id', BlockAccessMaterializer::GRANT_PREFIX.$primary->id)
            ->firstOrFail();

        $this->assertSame('2000.00', $deposit->fresh()->consumed_amount);
        $receipts = count(Mail::queued(PurchaseConfirmationMail::class));

        $sibling->update(['status' => 'canceled']);
        $sibling->update(['status' => 'paid']);

        $deposit->refresh();
        $this->assertSame('2000.00', $deposit->consumed_amount);
        $this->assertSame(3000.0, $this->tariffFor($course)->prepaidCreditForUser($student));
        $this->assertSame($receipts, count(Mail::queued(PurchaseConfirmationMail::class)));

        $primary->update(['status' => 'canceled']);
        $deposit->refresh();
        $this->assertNull($deposit->consumed_amount);
        $this->assertNull($deposit->deposit_consumed_at);
    }

    public function test_canceling_a_sibling_with_a_positive_marker_does_not_restore_the_primary_credit(): void
    {
        [, , $deposit, $primary] = $this->paidRangeWithPartialDeposit();
        $sibling = Payment::query()
            ->where('transaction_id', BlockAccessMaterializer::GRANT_PREFIX.$primary->id)
            ->firstOrFail();

        DB::table('payments')->where('id', $sibling->id)->update(['deposit_credit_applied' => 2000]);
        $sibling->refresh();
        $sibling->update(['status' => 'canceled']);

        $deposit->refresh();
        $this->assertSame('2000.00', $deposit->consumed_amount);
        $this->assertSame('paid', $primary->fresh()->status);
    }

    public function test_legacy_sibling_with_a_null_marker_does_not_burn_the_deposit(): void
    {
        [$course, $student, $deposit, $primary] = $this->paidRangeWithDeposit();
        $sibling = Payment::query()
            ->where('transaction_id', BlockAccessMaterializer::GRANT_PREFIX.$primary->id)
            ->firstOrFail();

        DB::table('payments')->where('id', $sibling->id)->update(['deposit_credit_applied' => null]);
        $sibling->refresh();
        $this->assertNull($sibling->deposit_credit_applied);

        $sibling->update(['status' => 'canceled']);
        $sibling->update(['status' => 'paid']);

        $this->assertDepositUntouched($deposit);
        $this->assertSame(2000.0, $this->tariffFor($course)->prepaidCreditForUser($student));
    }

    /**
     * @return array{0: Course, 1: User, 2: Payment, 3: Payment}
     */
    private function paidRangeWithDeposit(): array
    {
        $group = Group::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        $course->groups()->attach($group);
        $student = User::factory()->create();
        $deposit = Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 2000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);
        $primary = Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 5000,
            'tariff' => 'block_1',
            'status' => 'pending',
            'start_block' => 1,
            'end_block' => 2,
            'deposit_credit_applied' => 0,
        ]);
        $primary->update(['status' => 'paid']);

        return [$course, $student, $deposit->fresh(), $primary->fresh()];
    }

    /**
     * @return array{0: Course, 1: User, 2: Payment, 3: Payment}
     */
    private function paidRangeWithPartialDeposit(): array
    {
        $group = Group::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        $course->groups()->attach($group);
        $student = User::factory()->create(['email' => 'sibling-partial-'.uniqid().'@example.test']);
        $deposit = Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 5000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);
        $primary = Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 6000,
            'tariff' => 'block_1',
            'status' => 'pending',
            'start_block' => 1,
            'end_block' => 2,
            'deposit_credit_applied' => 2000,
        ]);
        $primary->update(['status' => 'paid']);

        return [$course, $student, $deposit->fresh(), $primary->fresh()];
    }

    private function tariffFor(Course $course): Tariff
    {
        return Tariff::factory()->for($course)->create([
            'price' => 8000,
            'is_active' => true,
        ]);
    }

    private function assertDepositUntouched(Payment $deposit): void
    {
        $deposit->refresh();
        $this->assertNull($deposit->consumed_amount);
        $this->assertNull($deposit->deposit_consumed_at);
    }
}
