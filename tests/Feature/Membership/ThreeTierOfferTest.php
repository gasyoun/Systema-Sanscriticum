<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ClubMembershipService;
use App\Services\Membership\ThreeTierOffer;

/**
 * H8790 — утверждённое трёхплановое предложение (Чандала / Шикша / Арий).
 *
 * Шесть цен, маппинг платежа в тир, серверный чекаут-гард, граница отмены и
 * сохранность купленного курса. Синтетика: живых списаний нет.
 */
final class ThreeTierOfferTest extends MembershipTestCase
{
    /** @var array<string, array<int, int>> */
    private const APPROVED = [
        'club' => [1 => 2000, 3 => 6000, 12 => 24000],
        'top' => [1 => 5000, 3 => 15000, 12 => 60000],
    ];

    private function enableOffer(): void
    {
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
    }

    public function test_flag_off_keeps_historical_price_grid(): void
    {
        config()->set('features.membership_three_tier_offer', false);

        // Прежняя сетка: скидки 5% / 15% из membership.terms.
        $this->assertSame(5700, MembershipTier::Club->priceForTerm(3));
        $this->assertSame(20400, MembershipTier::Club->priceForTerm(12));
        $this->assertSame(51000, MembershipTier::Top->priceForTerm(12));
    }

    public function test_all_six_approved_prices_are_served_when_offer_is_on(): void
    {
        $this->enableOffer();

        foreach (self::APPROVED as $tierCode => $terms) {
            $tier = MembershipTier::from($tierCode);

            foreach ($terms as $months => $expected) {
                $this->assertSame(
                    $expected,
                    $tier->priceForTerm($months),
                    "{$tierCode} / {$months} мес должно стоить {$expected} ₽"
                );
            }
        }
    }

    public function test_payment_key_and_tier_mapping_for_all_six_terms(): void
    {
        $this->enableOffer();
        $service = app(ClubMembershipService::class);
        $offer = app(ThreeTierOffer::class);
        $user = User::factory()->create();

        foreach (self::APPROVED as $tierCode => $terms) {
            $tier = MembershipTier::from($tierCode);

            foreach (array_keys($terms) as $months) {
                $tariff = $this->clubTariff($months, $tier);

                $this->assertSame("membership_{$tierCode}_{$months}m", $tariff->accessKey());
                $this->assertSame($terms[$months], (int) $tariff->price);
                $this->assertTrue($tariff->hasExpectedMembershipPrice());
                $this->assertSame($terms[$months], $offer->approvedPriceFor($tariff));

                $payment = Payment::create([
                    'user_id' => $user->id,
                    'course_id' => $this->clubCourse->id,
                    'amount' => (float) $tariff->price,
                    'tariff' => $tariff->accessKey(),
                    'status' => 'paid',
                ]);

                $this->assertSame($tier, $service->tierFor($payment), "платёж {$tariff->accessKey()} должен дать тир {$tierCode}");
            }
        }
    }

    public function test_checkout_refuses_a_tariff_price_that_drifted_from_the_grid(): void
    {
        $this->enableOffer();

        $drifted = Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'price' => 1000,
            'membership_months' => 3,
            'membership_tier' => MembershipTier::Club,
            'is_active' => true,
        ]);

        $this->get(route('checkout.show', $drifted))->assertStatus(409);
    }

    public function test_checkout_refuses_an_unsold_term(): void
    {
        $this->enableOffer();

        $sixMonths = Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'price' => 6000,
            'membership_months' => 6,
            'membership_tier' => MembershipTier::Club,
            'is_active' => true,
        ]);

        $this->get(route('checkout.show', $sixMonths))->assertStatus(409);
    }

    public function test_checkout_price_is_server_side_not_client_supplied(): void
    {
        $this->enableOffer();

        $tariff = $this->clubTariff(12, MembershipTier::Top);

        // Клиентские ?price=/?amount= не участвуют в расчёте: сумма — из строки тарифа.
        $response = $this->get(route('checkout.show', $tariff).'?price=1&amount=1&membership_tier=club');
        $response->assertOk();
        $this->assertSame(60000.0, (float) $response->viewData('finalPrice'));
    }

    public function test_storefront_renders_three_plans_with_six_prices_when_offer_is_on(): void
    {
        $this->enableOffer();
        config()->set('features.club_membership', true);

        foreach (self::APPROVED as $tierCode => $terms) {
            foreach (array_keys($terms) as $months) {
                $this->clubTariff($months, MembershipTier::from($tierCode));
            }
        }

        $response = $this->get('/klub');
        $response->assertOk()
            ->assertSee('Чандала')
            ->assertSee('Шикша')
            ->assertSee('Арий')
            ->assertSee('6 000')
            ->assertSee('60 000');
    }

    public function test_cancellation_ends_at_term_end_and_preserves_purchased_access(): void
    {
        $this->enableOffer();
        $user = User::factory()->create();
        $this->payClub($user, 3, MembershipTier::Club);
        $ordinaryGroup = $this->enrollInOrdinaryCourse($user);

        $service = app(ClubMembershipService::class);
        $before = $service->activeFor($user);
        $this->assertNotNull($before, 'платный период должен существовать до отмены');

        $cancelled = $service->cancelRenewal($user);
        $this->assertNotNull($cancelled);
        $this->assertNotNull($cancelled->renewal_cancelled_at, 'отмена — это отметка, а не снятие права');
        $this->assertTrue($cancelled->ends_at->equalTo($before->ends_at), 'конец оплаченного срока не сдвигается');

        // Права подписки живут до конца оплаченного срока.
        $this->assertTrue(app(ClubEntitlement::class)->allows($user, 'grammar_concordance'));
        // Купленный обычный курс не задет.
        $this->assertTrue($user->groups()->where('groups.id', $ordinaryGroup->id)->exists());
    }

    public function test_rollback_of_offer_flags_leaves_gated_surfaces_on_existing_gate(): void
    {
        // Флаг предложения OFF — поверхности не появляются, доступ к ним решает
        // прежний ClubEntitlement, а не новый контур.
        config()->set('features.membership_three_tier_offer', false);
        $this->assertFalse(app(ThreeTierOffer::class)->enabled());

        // Флаг OFF → маршрут отвечает 404 (поверхности нет), а не 403.
        $free = User::factory()->create();
        $this->actingAs($free)->get('/dvaram/concordance')->assertNotFound();
    }
}
