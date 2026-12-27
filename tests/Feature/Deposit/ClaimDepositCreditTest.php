<?php

declare(strict_types=1);

namespace Tests\Feature\Deposit;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Заявка с ручной сверкой пишет номинал тарифа и бронь в цену не включает.
 * Пустой deposit_credit_applied раньше попадал в легаси-ветку и гасил депозит целиком.
 */
class ClaimDepositCreditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();

        config([
            'services.paypal.enabled' => true,
            'services.paypal.trust_existing_students' => true,
            'billing.company_invoice.enabled' => true,
        ]);
    }

    /** @test */
    public function trusted_paypal_claim_leaves_the_unapplied_deposit(): void
    {
        [$user, $course, $tariff, $deposit] = $this->studentWithDeposit();

        $this->actingAs($user)->post(route('paypal.claim.store', $tariff), [
            'foreign_amount' => 40,
            'paypal_payer' => 'payer@example.com',
            'paid_on' => '2026-08-22',
            'foreign_currency' => 'EUR',
            'paypal_txn' => 'TX-DEP-KEEP',
        ])->assertRedirect(route('paypal.claim.show', $tariff));

        $claim = Payment::query()->where('provider', Payment::PROVIDER_PAYPAL)->latest('id')->firstOrFail();

        $this->assertSame('paid', $claim->status);
        $this->assertSame(4800.0, (float) $claim->amount);
        $this->assertSame(0.0, (float) $claim->deposit_credit_applied);
        $this->assertDepositUntouched($deposit, $tariff, $user);
        $this->assertTrue($user->fresh()->groups()->where('groups.id', $course->groups()->first()->id)->exists());
    }

    /** @test */
    public function confirmed_paypal_claim_without_a_marker_leaves_the_deposit(): void
    {
        [$user, $course, $tariff, $deposit] = $this->studentWithDeposit();

        $claim = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 4800,
            'tariff' => $tariff->accessKey(),
            'status' => 'pending',
            'provider' => Payment::PROVIDER_PAYPAL,
        ]);

        $this->assertNull($claim->deposit_credit_applied);

        $claim->update(['status' => 'paid']);

        $this->assertDepositUntouched($deposit, $tariff, $user);
    }

    /** @test */
    public function confirmed_company_invoice_leaves_the_unapplied_deposit(): void
    {
        [$user, $course, $tariff, $deposit] = $this->studentWithDeposit();

        $this->actingAs($user)->post(route('invoice.claim.store', $tariff), [
            'company_name' => 'ООО Ромашка',
            'inn' => '7707083893',
            'legal_address' => 'Москва',
        ])->assertRedirect();

        $invoice = Payment::query()->where('provider', Payment::PROVIDER_INVOICE)->latest('id')->firstOrFail();
        $this->assertSame('pending', $invoice->status);
        $this->assertSame(0.0, (float) $invoice->deposit_credit_applied);

        $invoice->update(['status' => 'paid']);

        $this->assertDepositUntouched($deposit, $tariff, $user);
        $this->assertTrue($user->fresh()->courses()->where('courses.id', $course->id)->exists());
    }

    /** @test */
    public function legacy_payment_without_a_provider_still_consumes_the_deposit(): void
    {
        [$user, $course, $tariff, $deposit] = $this->studentWithDeposit();

        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 4800,
            'tariff' => $tariff->accessKey(),
            'status' => 'paid',
        ]);

        $deposit->refresh();
        $this->assertNotNull($deposit->deposit_consumed_at);
        $this->assertSame(2000.0, (float) $deposit->consumed_amount);
        $this->assertSame(0.0, $tariff->prepaidCreditForUser($user->fresh()));
    }

    /**
     * @return array{0: User, 1: Course, 2: Tariff, 3: Payment}
     */
    private function studentWithDeposit(): array
    {
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->block(2)->create(['price' => 4800]);
        $user = User::factory()->create(['created_at' => now()->subDays(30)]);
        $deposit = Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 2000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        return [$user, $course, $tariff, $deposit];
    }

    private function assertDepositUntouched(Payment $deposit, Tariff $tariff, User $user): void
    {
        $deposit->refresh();

        $this->assertNull($deposit->deposit_consumed_at);
        $this->assertNull($deposit->consumed_amount);
        $this->assertSame(2000.0, $tariff->prepaidCreditForUser($user->fresh()));
    }
}
