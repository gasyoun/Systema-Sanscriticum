<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\MarketingSetting;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HiddenCourseStorefrontCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        MarketingSetting::flushCached();
        MarketingSetting::create(['deposit_enabled' => true]);

        Http::fake([
            '*' => Http::response([
                'Data' => [
                    'paymentLink' => 'https://pay.tochka.com/redirect/storefront',
                    'paymentLinkId' => 'tochka_storefront',
                ],
            ], 200),
        ]);
    }

    public function test_hidden_course_rejects_deposit_and_trial_but_keeps_curator_checkout(): void
    {
        $course = Course::factory()->create([
            'slug' => 'hidden-storefront-checkout',
            'is_visible' => false,
            'is_active' => true,
            'deposit_amount' => 1500,
        ]);
        $schedule = Schedule::create([
            'title' => 'Hidden trial',
            'course_id' => $course->id,
            'group_id' => null,
            'start' => now()->addDays(2),
            'link' => 'https://zoom.us/j/999',
        ]);
        $course->update(['trial_price' => 500, 'trial_schedule_id' => $schedule->id]);
        $tariff = Tariff::factory()->for($course)->create(['is_active' => true]);

        $this->get(route('shop.course.show', $course->slug))->assertNotFound();
        $this->get(route('checkout.show', $tariff))->assertOk();

        $this->post(route('deposit.create', $course->slug), [
            'name' => 'Скрытый',
            'email' => 'hidden-deposit@example.test',
        ])->assertNotFound();

        $this->post(route('trial.create', $course->slug), [
            'surname' => 'Скрытый',
            'name' => 'Пробный',
            'email' => 'hidden-trial@example.test',
            'city' => 'Москва',
        ])->assertNotFound();

        $this->assertSame(0, Payment::query()->where('course_id', $course->id)->count());
        $this->assertSame(0, User::query()->whereIn('email', [
            'hidden-deposit@example.test',
            'hidden-trial@example.test',
        ])->count());
    }

    public function test_visible_archived_course_refuses_deposit_after_course_purchase_gate(): void
    {
        // #6208 (refuse new purchases of archived courses): is_active=false is an
        // archived course even while is_visible=true, so the deposit is refused
        // like every other checkout surface.
        $course = Course::factory()->create([
            'slug' => 'visible-inactive-deposit',
            'is_visible' => true,
            'is_active' => false,
            'deposit_amount' => 1200,
        ]);

        $this->post(route('deposit.create', $course->slug), [
            'name' => 'Видимый',
            'email' => 'visible-deposit@example.test',
        ])->assertNotFound();

        $this->assertDatabaseMissing('payments', [
            'course_id' => $course->id,
            'tariff' => 'deposit',
        ]);
    }

    public function test_private_archive_offer_rejects_deposit_while_the_flag_is_on(): void
    {
        config()->set('features.membership_private_archives', true);
        $slug = (string) config('membership.private_archives.archives.yoga_sutras.offer_course_slug');

        $course = Course::factory()->create([
            'slug' => $slug,
            'is_visible' => true,
            'deposit_amount' => 900,
        ]);

        $this->get(route('shop.course.show', $course->slug))->assertNotFound();

        $this->post(route('deposit.create', $course->slug), [
            'name' => 'Архив',
            'email' => 'archive-deposit@example.test',
        ])->assertNotFound();

        $this->assertSame(0, Payment::query()->where('course_id', $course->id)->count());
        $this->assertDatabaseMissing('users', ['email' => 'archive-deposit@example.test']);
    }
}
