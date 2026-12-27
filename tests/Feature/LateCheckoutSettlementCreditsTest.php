<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Prana\PranaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LateCheckoutSettlementCreditsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    public function test_late_paid_after_failed_checkout_reholds_prana_and_referral_credit(): void
    {
        [$user, $payment] = $this->heldCheckout(prana: 40, referral: 150);

        $payment->update(['status' => 'failed']);

        $this->assertSame(40, (int) $user->fresh()->prana_balance);
        $this->assertSame(150.0, (float) $user->fresh()->referral_credit);
        $this->assertSame(0.0, (float) $payment->fresh()->referral_credit_applied);

        $payment->fresh()->update(['status' => 'paid']);

        $settled = $payment->fresh();
        $this->assertSame('paid', $settled->status);
        // Покупка начисляет 50 праны; удержанные 40 снова списаны.
        $this->assertSame(50, (int) $user->fresh()->prana_balance);
        $this->assertSame(0.0, (float) $user->fresh()->referral_credit);
        $this->assertSame(150.0, (float) $settled->referral_credit_applied);
        $this->assertNull($settled->claimMeta('checkout_referral_refunded'));
    }

    public function test_second_failure_refunds_the_reheld_credit_once(): void
    {
        [$user, $payment] = $this->heldCheckout(prana: 40, referral: 150);

        $payment->update(['status' => 'failed']);
        $payment->fresh()->update(['status' => 'paid']);
        $payment->fresh()->update(['status' => 'failed']);
        $payment->fresh()->update(['status' => 'failed']);

        // 50 за покупку остаются, повторно удержанные 40 возвращаются один раз.
        $this->assertSame(90, (int) $user->fresh()->prana_balance);
        $this->assertSame(150.0, (float) $user->fresh()->referral_credit);
        $this->assertSame(0.0, (float) $payment->fresh()->referral_credit_applied);
    }

    public function test_late_paid_still_settles_when_returned_credit_was_spent(): void
    {
        [$user, $payment] = $this->heldCheckout(prana: 40, referral: 150);

        $payment->update(['status' => 'failed']);
        $user->fresh()->forceFill(['prana_balance' => 0, 'referral_credit' => 0])->save();

        $payment->fresh()->update(['status' => 'paid']);

        $settled = $payment->fresh();
        $this->assertSame('paid', $settled->status);
        $this->assertSame(50, (int) $user->fresh()->prana_balance);
        $this->assertSame(0.0, (float) $user->fresh()->referral_credit);
        $this->assertSame(40, (int) $settled->claimMeta('prana_shortfall'));
        $this->assertSame(150.0, (float) $settled->claimMeta('referral_credit_shortfall'));
    }

    public function test_later_settlement_collects_referral_credit_still_owed(): void
    {
        [$user, $payment] = $this->heldCheckout(prana: 40, referral: 150);

        $payment->update(['status' => 'failed']);
        $user->fresh()->forceFill(['referral_credit' => 50])->save();
        $payment->fresh()->update(['status' => 'paid']);

        $partial = $payment->fresh();
        $this->assertSame(50.0, (float) $partial->referral_credit_applied);
        $this->assertSame(100.0, (float) $partial->claimMeta('referral_credit_shortfall'));

        $payment->fresh()->update(['status' => 'failed']);
        $user->fresh()->forceFill(['referral_credit' => 150])->save();
        $payment->fresh()->update(['status' => 'paid']);

        $settled = $payment->fresh();
        $this->assertSame('paid', $settled->status);
        $this->assertSame(150.0, (float) $settled->referral_credit_applied);
        $this->assertNull($settled->claimMeta('referral_credit_shortfall'));
        $this->assertSame(0.0, (float) $user->fresh()->referral_credit);
    }

    /**
     * @return array{0: User, 1: Payment}
     */
    private function heldCheckout(int $prana, float $referral): array
    {
        $course = Course::factory()->create();
        $tariff = Tariff::factory()->for($course)->create(['price' => 5000]);
        $user = User::factory()->create([
            'prana_balance' => $prana,
            'referral_credit' => $referral,
        ]);

        $payment = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 5000 - $referral,
            'tariff' => $tariff->accessKey(),
            'status' => 'pending',
            'prana_spent' => $prana,
            'referral_credit_applied' => $referral,
        ]);

        app(PranaService::class)->spend($user, $prana, 'spent_on_purchase', $payment);
        $user->decrement('referral_credit', $referral);

        return [$user->fresh(), $payment->fresh()];
    }
}
