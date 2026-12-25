<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Подписанный возврат с банка опознаёт заказ гостю без сессии.
 * Чужой вошедший аккаунт не должен увидеть сумму, курс и номер платежа.
 */
class SignedReturnOwnerGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_other_student_cannot_read_signed_success_order(): void
    {
        config([
            'features.checkout_signed_return_url' => true,
            'analytics.vk_pixel.enabled' => true,
            'analytics.vk_pixel.shop_pixel_id' => '123456',
        ]);

        $owner = User::factory()->create();
        $other = User::factory()->create();
        $course = Course::factory()->create([
            'title' => 'Закрытый заказ возврата',
            'slug' => 'signed-return-owner-course',
        ]);
        $payment = Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $owner->id,
            'course_id' => $course->id,
            'amount' => 13579,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        $url = URL::temporarySignedRoute('payment.success', now()->addDay(), ['payment' => $payment->id]);

        $this->get($url)
            ->assertOk()
            ->assertDontSee('Закрытый заказ возврата', false)
            ->assertDontSee('13 579', false)
            ->assertDontSee('13579', false)
            ->assertDontSee('vk_payment_success_'.$payment->id, false);

        $this->actingAs($other)->get($url)
            ->assertOk()
            ->assertDontSee('Закрытый заказ возврата', false)
            ->assertDontSee('13 579', false)
            ->assertDontSee('13579', false)
            ->assertDontSee('vk_payment_success_'.$payment->id, false)
            ->assertViewHas('payment', null);

        $this->actingAs($owner)->get($url)
            ->assertOk()
            ->assertSee('Закрытый заказ возврата', false)
            ->assertSee('13 579', false)
            ->assertSee('vk_payment_success_'.$payment->id, false);
    }

    public function test_other_student_cannot_retry_foreign_signed_fail_course(): void
    {
        config(['features.checkout_signed_return_url' => true]);

        $owner = User::factory()->create();
        $other = User::factory()->create();
        $course = Course::factory()->create([
            'title' => 'Курс чужого отказа',
            'slug' => 'signed-fail-owner-course',
            'is_visible' => true,
        ]);
        $payment = Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $owner->id,
            'course_id' => $course->id,
            'amount' => 5000,
            'tariff' => 'full',
            'status' => 'pending',
        ]));

        $url = URL::temporarySignedRoute('payment.fail', now()->addDay(), ['payment' => $payment->id]);

        $this->actingAs($other)->get($url)
            ->assertOk()
            ->assertDontSee('signed-fail-owner-course', false);

        $this->actingAs($owner)->get($url)
            ->assertOk()
            ->assertSee('signed-fail-owner-course', false);

        auth()->logout();
        $this->get($url)
            ->assertOk()
            ->assertSee('signed-fail-owner-course', false);
    }
}
