<?php

declare(strict_types=1);

namespace Tests\Feature\Deposit;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Tariff;
use App\Models\User;
use App\Services\DebtPaymentResolver;
use App\Services\PromiseFulfillment;
use App\Services\StudentDebtsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DebtDepositCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_promise_leaves_an_unapplied_deposit(): void
    {
        $this->fakeTochka('https://pay.tochka.test/promise');

        [$user, $course, $deposit] = $this->studentWithDeposit(2000);
        $promise = $this->promise($user, $course, 4000);

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect('https://pay.tochka.test/promise');

        $payment = $this->pendingSelfService($user);
        $this->assertSame(4000.0, (float) $payment->amount);
        $this->assertExplicitZeroDepositMarker($payment);

        $payment->update(['status' => 'paid']);

        $deposit->refresh();
        $this->assertNull($deposit->deposit_consumed_at);
        $this->assertSame(0.0, (float) ($deposit->consumed_amount ?? 0));
        $this->assertSame(PaymentPromise::STATUS_FULFILLED, $promise->fresh()->status);
    }

    public function test_paid_pay_all_leaves_an_unapplied_deposit(): void
    {
        $this->fakeTochka('https://pay.tochka.test/all');

        [$user, $course, $deposit] = $this->studentWithDeposit(1500);
        $this->promise($user, $course, 4000);

        $this->actingAs($user)
            ->post(route('student.debt.course.pay-all', $course))
            ->assertRedirect('https://pay.tochka.test/all');

        $payment = $this->pendingSelfService($user);
        $this->assertSame(4000.0, (float) $payment->amount);
        $this->assertExplicitZeroDepositMarker($payment);

        $payment->update(['status' => 'paid']);

        $deposit->refresh();
        $this->assertNull($deposit->deposit_consumed_at);
        $this->assertSame(0.0, (float) ($deposit->consumed_amount ?? 0));
    }

    public function test_curator_fulfilment_leaves_an_unapplied_deposit(): void
    {
        [$user, $course, $deposit] = $this->studentWithDeposit(1500);
        $promise = PaymentPromise::withoutEvents(fn () => $this->promise($user, $course, 4000));

        $payment = app(PromiseFulfillment::class)->fulfil($promise, [
            'amount' => 4000,
            'start_block' => 1,
            'end_block' => 1,
        ]);

        $this->assertSame(4000.0, (float) $payment->amount);
        $this->assertExplicitZeroDepositMarker($payment);

        $deposit->refresh();
        $this->assertNull($deposit->deposit_consumed_at);
        $this->assertSame(0.0, (float) ($deposit->consumed_amount ?? 0));
    }

    public function test_bundle_applies_the_course_deposit_once(): void
    {
        $this->fakeTochka('https://pay.tochka.test/bundle');
        config(['features.debt_strict_block_coverage' => true]);

        $user = User::factory()->create();
        $course = $this->twoBlockDebtCourse($user);
        $deposit = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 3000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        $debt = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertNotNull($debt);
        $this->assertSame(5000.0, (float) $debt->debt_amount);

        $opts = app(DebtPaymentResolver::class)->optionsFor($debt, $user);
        $this->assertSame(5000.0, (float) $opts['bundle']['amount']);

        $this->actingAs($user)
            ->post(route('student.debt.course.pay-bundle', $course))
            ->assertRedirect('https://pay.tochka.test/bundle');

        $payment = $this->pendingSelfService($user);
        $this->assertSame(5000.0, (float) $payment->amount);
        $this->assertSame(3000.0, (float) $payment->deposit_credit_applied);

        $payment->update(['status' => 'paid']);

        $deposit->refresh();
        $this->assertNotNull($deposit->deposit_consumed_at);
        $this->assertSame(3000.0, (float) $deposit->consumed_amount);
    }

    public function test_bundle_quotes_only_the_locked_deposit_residual(): void
    {
        $this->fakeTochka('https://pay.tochka.test/bundle-residual');
        config(['features.debt_strict_block_coverage' => true]);

        $user = User::factory()->create();
        $course = $this->twoBlockDebtCourse($user);
        $deposit = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 3000,
            'consumed_amount' => 1000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        $this->actingAs($user)
            ->post(route('student.debt.course.pay-bundle', $course))
            ->assertRedirect('https://pay.tochka.test/bundle-residual');

        $payment = $this->pendingSelfService($user);
        $this->assertSame(6000.0, (float) $payment->amount);
        $this->assertSame('2000.00', $payment->fresh()->deposit_credit_applied);
        $this->assertSame(1000.0, (float) $deposit->fresh()->consumed_amount);
    }

    public function test_bundle_does_not_apply_the_same_deposit_to_each_block(): void
    {
        $this->fakeTochka('https://pay.tochka.test/bundle-half');
        config(['features.debt_strict_block_coverage' => true]);

        $user = User::factory()->create();
        $course = $this->twoBlockDebtCourse($user);
        $deposit = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 5000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        $this->actingAs($user)
            ->post(route('student.debt.course.pay-bundle', $course))
            ->assertRedirect('https://pay.tochka.test/bundle-half');

        $payment = $this->pendingSelfService($user);
        $this->assertSame(3000.0, (float) $payment->amount);
        $this->assertSame(5000.0, (float) $payment->deposit_credit_applied);

        $payment->update(['status' => 'paid']);

        $deposit->refresh();
        $this->assertNotNull($deposit->deposit_consumed_at);
        $this->assertSame(5000.0, (float) $deposit->consumed_amount);
    }

    public function test_empty_promise_amount_applies_the_deposit_once_when_strict_coverage_is_on(): void
    {
        $this->fakeTochka('https://pay.tochka.test/empty-promise');
        config(['features.debt_strict_block_coverage' => true]);

        $user = User::factory()->create();
        $course = $this->twoBlockDebtCourse($user);
        $deposit = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 1500,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);
        $promise = PaymentPromise::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => null,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect('https://pay.tochka.test/empty-promise');

        $payment = $this->pendingSelfService($user);
        $this->assertSame(6500.0, (float) $payment->amount);
        $this->assertSame('1500.00', $payment->fresh()->deposit_credit_applied);

        $payment->update(['status' => 'paid']);

        $deposit->refresh();
        $this->assertSame(1500.0, (float) $deposit->consumed_amount);
    }

    public function test_empty_promise_requotes_after_another_payment_consumed_the_deposit(): void
    {
        $this->fakeTochka('https://pay.tochka.test/requote');
        config(['features.debt_strict_block_coverage' => true]);

        $user = User::factory()->create();
        $course = $this->twoBlockDebtCourse($user);
        $deposit = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 1500,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);
        $promise = PaymentPromise::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => null,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);

        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 2500,
            'tariff' => 'block_3',
            'status' => 'paid',
            'start_block' => 3,
            'end_block' => 3,
            'deposit_credit_applied' => 1500,
        ]);
        $deposit->refresh();
        $this->assertSame(1500.0, (float) $deposit->consumed_amount);

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect('https://pay.tochka.test/requote');

        $payment = $this->pendingSelfService($user);
        $this->assertSame(4000.0, (float) $payment->amount);
        $this->assertExplicitZeroDepositMarker($payment);
    }

    public function test_legacy_payment_without_a_marker_still_consumes_the_deposit(): void
    {
        [$user, $course, $deposit] = $this->studentWithDeposit(1500);

        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 4000,
            'tariff' => 'block_1',
            'status' => 'paid',
            'start_block' => 1,
            'end_block' => 1,
            'is_conditional' => false,
        ]);

        $deposit->refresh();
        $this->assertNotNull($deposit->deposit_consumed_at);
        $this->assertSame(1500.0, (float) $deposit->consumed_amount);
    }

    /** @return array{0: User, 1: Course, 2: Payment} */
    private function studentWithDeposit(float $amount): array
    {
        $user = User::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        CourseBlock::factory()->for($course)->current()->create(['number' => 1]);

        $deposit = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => $amount,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        return [$user, $course, $deposit];
    }

    private function promise(User $user, Course $course, float $amount): PaymentPromise
    {
        return PaymentPromise::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => $amount,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);
    }

    private function twoBlockDebtCourse(User $user): Course
    {
        $course = Course::factory()->create(['is_active' => true]);
        CourseBlock::factory()->for($course)->create(['number' => 1]);
        CourseBlock::factory()->for($course)->create(['number' => 2]);
        CourseBlock::factory()->for($course)->create(['number' => 3]);
        CourseBlock::factory()->for($course)->current()->create(['number' => 4]);

        foreach ([1, 2] as $n) {
            Payment::create([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'amount' => 4000,
                'tariff' => 'block_'.$n,
                'status' => 'paid',
                'start_block' => $n,
                'end_block' => $n,
                'is_conditional' => false,
                'deposit_credit_applied' => 0,
            ]);
        }

        Tariff::create(['course_id' => $course->id, 'title' => 'Блок 3', 'type' => 'block', 'block_number' => 3, 'price' => 4000, 'is_active' => true]);
        Tariff::create(['course_id' => $course->id, 'title' => 'Блок 4', 'type' => 'block', 'block_number' => 4, 'price' => 4000, 'is_active' => true]);

        return $course;
    }

    private function pendingSelfService(User $user): Payment
    {
        return Payment::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->where('is_self_service', true)
            ->firstOrFail();
    }

    private function assertExplicitZeroDepositMarker(Payment $payment): void
    {
        $fresh = Payment::query()->findOrFail($payment->id);

        $this->assertNotNull($fresh->deposit_credit_applied);
        $this->assertSame('0.00', $fresh->deposit_credit_applied);
    }

    private function fakeTochka(string $link): void
    {
        Http::fake([
            '*/payments_with_receipt' => Http::response([
                'Data' => ['paymentLink' => $link, 'paymentLinkId' => 'pl-debt'],
            ], 200),
        ]);
    }
}
