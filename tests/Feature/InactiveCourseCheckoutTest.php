<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseWaitlistItem;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InactiveCourseCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        Http::fake([
            'enter.tochka.com/*' => Http::response([
                'Data' => [
                    'paymentLink' => 'https://pay.tochka.com/redirect/course-gate',
                    'paymentLinkId' => 'course_gate_tx',
                ],
            ]),
        ]);
        config([
            'services.paypal.enabled' => true,
            'services.bank_claim.enabled' => true,
            'services.teacher_pay.enabled' => true,
            'services.gasuns_pay.enabled' => true,
            'billing.company_invoice.enabled' => true,
        ]);
        MarketingSetting::flushCached();
        MarketingSetting::create(['deposit_enabled' => true]);
    }

    public function test_archived_visible_course_refuses_new_purchase_and_hides_tariffs(): void
    {
        [$course, $tariff] = $this->courseWithTariff([
            'is_active' => false,
            'is_visible' => true,
            'deposit_amount' => 1000,
        ]);
        $user = User::factory()->create();

        $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee('Набор закрыт')
            ->assertDontSee('Выбрать тариф')
            ->assertDontSee(route('checkout.show', $tariff), false)
            ->assertDontSee('Забронировать');

        $this->actingAs($user)->get(route('checkout.show', $tariff))->assertNotFound();
        $this->actingAs($user)->post(route('checkout.promo', $tariff), ['code' => 'ANY'])->assertNotFound();
        $this->actingAs($user)
            ->post(route('payment.create'), $this->paymentPayload($tariff))
            ->assertNotFound();
        $this->get(route('paypal.claim.show', $tariff))->assertNotFound();
        $this->get(route('bank.claim.show', $tariff))->assertNotFound();
        $this->get(route('teacherpay.claim.show', $tariff))->assertNotFound();
        $this->get(route('gasunspay.claim.show', $tariff))->assertNotFound();
        $this->get(route('invoice.claim.show', $tariff))->assertNotFound();
        $this->actingAs($user)->post(route('deposit.create', $course->slug))->assertNotFound();

        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_archived_hidden_course_refuses_direct_checkout(): void
    {
        [, $tariff] = $this->courseWithTariff([
            'is_active' => false,
            'is_visible' => false,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('checkout.show', $tariff))->assertNotFound();
        $this->actingAs($user)
            ->post(route('payment.create'), $this->paymentPayload($tariff))
            ->assertNotFound();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_guest_post_for_archived_course_creates_neither_user_nor_payment(): void
    {
        [, $tariff] = $this->courseWithTariff([
            'is_active' => false,
            'is_visible' => true,
        ]);

        $this->post(route('payment.create'), $this->paymentPayload($tariff) + [
            'name' => 'Иван',
            'surname' => 'Иванов',
            'city' => 'Москва',
            'email' => 'archived-course@example.test',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'archived-course@example.test']);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_hidden_active_course_still_sells_by_direct_checkout_link(): void
    {
        [, $tariff] = $this->courseWithTariff([
            'is_active' => true,
            'is_visible' => false,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('checkout.show', $tariff))->assertOk();
        $this->actingAs($user)
            ->post(route('payment.create'), $this->paymentPayload($tariff))
            ->assertRedirect('https://pay.tochka.com/redirect/course-gate');

        $this->assertDatabaseHas('payments', [
            'user_id' => $user->id,
            'tariff' => $tariff->accessKey(),
            'status' => 'pending',
        ]);
    }

    public function test_waitlist_payment_open_keeps_inactive_course_purchasable(): void
    {
        [$course, $tariff] = $this->courseWithTariff([
            'is_active' => false,
            'is_visible' => true,
        ]);
        CourseWaitlistItem::query()->create([
            'slug' => 'inactive-course-payment-open',
            'course_title' => $course->title,
            'teacher_name' => 'Преподаватель',
            'course_id' => $course->id,
            'status' => CourseWaitlistItem::STATUS_PAYMENT_OPEN,
            'is_listed' => true,
        ]);
        $user = User::factory()->create();

        $this->get(route('shop.course.show', $course->slug))
            ->assertOk()
            ->assertSee(route('checkout.show', $tariff), false);
        $this->actingAs($user)->get(route('checkout.show', $tariff))->assertOk();
        $this->actingAs($user)
            ->post(route('payment.create'), $this->paymentPayload($tariff))
            ->assertRedirect('https://pay.tochka.com/redirect/course-gate');

        $this->assertSame(1, Payment::query()->where('course_id', $course->id)->count());
    }

    public function test_archived_course_refuses_trial_checkout(): void
    {
        $course = Course::factory()->create([
            'is_active' => false,
            'is_visible' => true,
            'slug' => 'archived-trial',
        ]);
        $schedule = Schedule::create([
            'title' => 'Пробное',
            'course_id' => $course->id,
            'group_id' => null,
            'start' => now()->addDays(3)->setTime(7, 0),
            'link' => 'https://zoom.us/j/123456',
        ]);
        $course->update(['trial_price' => 500, 'trial_schedule_id' => $schedule->id]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('trial.create', $course->slug))
            ->assertNotFound();

        $this->assertDatabaseCount('payments', 0);
    }

    /**
     * @param  array<string, mixed>  $courseAttrs
     * @return array{0: Course, 1: Tariff}
     */
    private function courseWithTariff(array $courseAttrs): array
    {
        $course = Course::factory()->create($courseAttrs);
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create([
            'price' => 5000,
            'is_active' => true,
            'type' => 'full',
        ]);

        return [$course, $tariff];
    }

    /** @return array<string, string> */
    private function paymentPayload(Tariff $tariff): array
    {
        return [
            'oferta_accepted' => '1',
            'pd_consent' => '1',
            'tariff_id' => (string) $tariff->id,
        ];
    }
}
