<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Filament\Resources\PaymentResource\Pages\CreatePayment;
use App\Models\ClubMembership;
use App\Models\Payment;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * H8790: админка умеет провести платёж за подписку клуба.
 *
 * Форма «Платежи → Создать» должна предлагать ключ подписки
 * (`membership_club_1m`), а созданный paid-платёж — заводить клубный период.
 * Раньше в списке «Тариф (Доступ)» клубных тарифов не было, и при
 * membership_tiered=true платёж без явного тира отклонялся.
 */
class PaymentResourceClubTariffTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
    }

    public function test_admin_can_record_club_month_payment_and_membership_is_created(): void
    {
        $student = User::factory()->create();
        $this->clubTariff(1, MembershipTier::Club);

        Livewire::test(CreatePayment::class)
            ->fillForm([
                'user_id' => $student->id,
                'course_id' => $this->clubCourse->id,
                'tariff' => 'membership_club_1m',
                'status' => 'paid',
                'amount' => 2000,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $payment = Payment::query()->where('user_id', $student->id)->latest('id')->first();
        $this->assertNotNull($payment, 'платёж не создан');
        $this->assertSame('membership_club_1m', $payment->tariff);
        $this->assertSame('paid', $payment->status);

        $membership = ClubMembership::query()->where('payment_id', $payment->id)->first();
        $this->assertNotNull($membership, 'клубный период не заведён по платежу');
        $this->assertSame(1, $membership->term_months);
        $this->assertSame(MembershipTier::Club, $membership->tier_code);
        $this->assertTrue($membership->isActive());
    }
}
