<?php

declare(strict_types=1);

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
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Bughunt 15-12-2026 MEDIUM-1 (residual TOCTOU class): plain-путь чекаута
 * (без промокода и без депозита) раньше не перепроверял свежий pending под
 * локом строки юзера — два параллельных submit'а создавали две живые
 * платёжные ссылки на один курс, и обе можно было оплатить. Promo- и
 * deposit-ветки были закрыты ранее (H071/H7004); здесь — plain-ветка,
 * зеркало DebtPaymentController (окно 30 мин).
 */
class PlainPendingRecheckTest extends TestCase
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
                'Data' => ['paymentLink' => 'https://pay.tochka.com/redirect/abc', 'paymentLinkId' => 'tx_1'],
            ], 200),
        ]);
    }

    private function checkout(User $user, Tariff $tariff): TestResponse
    {
        return $this->actingAs($user)
            ->post(route('payment.create'), ['oferta_accepted' => '1', 'pd_consent' => '1', 'tariff_id' => $tariff->id]);
    }

    /** @test */
    public function second_plain_checkout_within_hold_window_is_rejected(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create(['price' => 10000]);

        // Первый plain-чекаут: создаётся pending.
        $this->checkout($user, $tariff)->assertRedirect('https://pay.tochka.com/redirect/abc');
        $this->assertSame(1, Payment::where('user_id', $user->id)->where('status', 'pending')->count());

        // Второй plain-чекаут в окне 30 минут → ошибка, НЕ новый заказ.
        $this->checkout($user, $tariff)->assertSessionHasErrors('tariff_id');

        $this->assertSame(1, Payment::where('user_id', $user->id)->count());
    }

    /** @test */
    public function plain_checkout_after_hold_window_expires_succeeds(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create(['price' => 10000]);

        $this->checkout($user, $tariff)->assertRedirect('https://pay.tochka.com/redirect/abc');

        // Первый pending «протух» за пределами окна (брошенный чекаут) —
        // новый заказ должен создаваться штатно.
        Payment::where('user_id', $user->id)
            ->update(['created_at' => now()->subMinutes(31)]);

        $this->checkout($user, $tariff)->assertRedirect('https://pay.tochka.com/redirect/abc');

        $this->assertSame(2, Payment::where('user_id', $user->id)->where('status', 'pending')->count());
    }

    /** @test */
    public function pending_deposit_payment_does_not_block_plain_checkout(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create(['price' => 10000]);

        // Свежий pending типа deposit — не заказ, а бронь: plain-чекаут не блокируется.
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 2000,
            'tariff' => 'deposit',
            'status' => 'pending',
        ]);

        $this->checkout($user, $tariff)->assertRedirect('https://pay.tochka.com/redirect/abc');

        $this->assertSame(1, Payment::where('user_id', $user->id)->where('tariff', 'deposit')->count());
        $this->assertSame(2, Payment::where('user_id', $user->id)->count());
    }

    /** @test */
    public function stale_session_promo_does_not_skip_the_pending_recheck(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create(['price' => 10000]);

        $this->checkout($user, $tariff)->assertRedirect('https://pay.tochka.com/redirect/abc');

        $this->actingAs($user)
            ->withSession(['promo_code' => 'NO-SUCH-CODE'])
            ->post(route('payment.create'), ['oferta_accepted' => '1', 'pd_consent' => '1', 'tariff_id' => $tariff->id])
            ->assertSessionHasErrors('tariff_id');

        $this->assertSame(1, Payment::where('user_id', $user->id)->count());
    }

    /** @test */
    public function live_session_promo_does_not_skip_the_pending_recheck(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create(['price' => 10000]);
        $promo = PromoCode::create(['code' => 'SALE20', 'type' => 'percent', 'value' => 20, 'is_active' => true]);

        $this->checkout($user, $tariff)->assertRedirect('https://pay.tochka.com/redirect/abc');

        $this->actingAs($user)
            ->withSession(['promo_code' => $promo->code])
            ->post(route('payment.create'), ['oferta_accepted' => '1', 'pd_consent' => '1', 'tariff_id' => $tariff->id])
            ->assertSessionHasErrors('tariff_id');

        $this->assertSame(1, Payment::where('user_id', $user->id)->count());
    }
}
