<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PersonalPromoOwnerGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        MarketingSetting::flushCached();

        Http::fake([
            'enter.tochka.com/*' => Http::response([
                'Data' => [
                    'paymentLink' => 'https://pay.tochka.com/redirect/abc',
                    'paymentLinkId' => 'tochka_tx_001',
                ],
            ], 200),
        ]);
    }

    public function test_another_student_cannot_apply_or_pay_with_someone_elses_prep_promo(): void
    {
        [$tariff, $owner, $other] = $this->rewardCheckout();

        $this->actingAs($other)
            ->postJson('/checkout/'.$tariff->id.'/promo', ['code' => 'PREP50-'.$owner->id])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertNull(session('promo_code'));

        $this->actingAs($other)
            ->withSession(['promo_code' => 'PREP50-'.$owner->id])
            ->get('/checkout/'.$tariff->id)
            ->assertOk()
            ->assertDontSee('PREP50-'.$owner->id, false);

        $this->actingAs($other)
            ->withSession(['promo_code' => 'PREP50-'.$owner->id])
            ->post(route('payment.create'), [
                'oferta_accepted' => '1',
                'pd_consent' => '1',
                'tariff_id' => $tariff->id,
            ])
            ->assertOk()
            ->assertViewIs('checkout.confirm-price')
            ->assertViewHas('newTotal', 10000.0);

        $this->assertSame(0, Payment::query()->where('user_id', $other->id)->count());

        $this->actingAs($other)
            ->post(route('payment.create'), [
                'oferta_accepted' => '1',
                'pd_consent' => '1',
                'tariff_id' => $tariff->id,
                'promo_lapse_confirmed' => '1',
                'confirmed_total' => 10000,
            ])
            ->assertRedirect('https://pay.tochka.com/redirect/abc');

        $payment = Payment::query()->where('user_id', $other->id)->firstOrFail();
        $this->assertEquals(10000, (float) $payment->amount);
        $this->assertNull($payment->promo_code_id);
    }

    public function test_guest_cannot_apply_a_personal_prep_promo(): void
    {
        [$tariff, $owner] = $this->rewardCheckout();

        $this->postJson('/checkout/'.$tariff->id.'/promo', ['code' => 'PREP50-'.$owner->id])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->get('/checkout/'.$tariff->id.'?promo=PREP50-'.$owner->id)
            ->assertOk()
            ->assertDontSee('5000', false);
    }

    public function test_owner_can_still_apply_and_pay_with_the_personal_promo(): void
    {
        [$tariff, $owner] = $this->rewardCheckout();

        $this->actingAs($owner)
            ->postJson('/checkout/'.$tariff->id.'/promo', ['code' => 'PREP50-'.$owner->id])
            ->assertOk()
            ->assertJsonPath('state.finalPrice', 5000);

        $this->actingAs($owner)
            ->post(route('payment.create'), [
                'oferta_accepted' => '1',
                'pd_consent' => '1',
                'tariff_id' => $tariff->id,
            ])
            ->assertRedirect('https://pay.tochka.com/redirect/abc');

        $payment = Payment::query()->where('user_id', $owner->id)->firstOrFail();
        $this->assertEquals(5000, (float) $payment->amount);
        $this->assertNotNull($payment->promo_code_id);
    }

    /**
     * @return array{0: Tariff, 1: User, 2: User}
     */
    private function rewardCheckout(): array
    {
        $course = Course::factory()->create(['is_visible' => true, 'is_active' => true]);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);

        $tariff = Tariff::factory()->block(1)->create([
            'course_id' => $course->id,
            'price' => 10000,
            'is_active' => true,
        ]);
        $owner = User::factory()->create(['role' => 'student']);
        $other = User::factory()->create(['role' => 'student']);

        PromoCode::create([
            'code' => 'PREP50-'.$owner->id,
            'type' => 'percent',
            'value' => 50,
            'course_id' => $course->id,
            'block_number' => 1,
            'usage_limit' => 1,
            'used_count' => 0,
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ]);

        return [$tariff, $owner, $other];
    }
}
