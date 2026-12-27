<?php

declare(strict_types=1);

namespace Tests\Feature\Deposit;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\BlockAccessMaterializer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $this->assertSame('0.00', $siblings->first()->deposit_credit_applied);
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
