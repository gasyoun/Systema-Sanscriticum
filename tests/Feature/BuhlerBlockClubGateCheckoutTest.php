<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BuhlerBlockClubGateCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Tariff $tariff;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.buhler_block_club_gate', true);

        $this->student = User::factory()->create();
        $this->student->id = 5837;
        $this->student->save();

        $course = Course::factory()->create(['slug' => BuhlerLessonPages::COURSE_SLUG]);
        $course->groups()->attach(Group::factory()->create()->id);

        $this->tariff = Tariff::create([
            'course_id' => $course->id,
            'title' => 'Блок 13',
            'type' => 'block',
            'block_number' => 13,
            'price' => 8000,
            'is_active' => true,
        ]);
    }

    public function test_checkout_page_refuses_block_13(): void
    {
        $response = $this->actingAs($this->student)->get(route('checkout.show', $this->tariff));

        $response->assertRedirect();
        $response->assertSessionHasErrors('tariff_id');
        $this->assertSame(0, Payment::count());
    }

    public function test_checkout_page_refusal_is_visible_after_the_redirect_back(): void
    {
        config()->set('features.cabinet_hybrid', true);

        $response = $this->actingAs($this->student)
            ->from(route('student.access'))
            ->get(route('checkout.show', $this->tariff));

        // Раньше отказ жил только в $errors, которые кабинет не рисует: кнопка
        // оплаты «просто перезагружала» страницу (17-12-2026).
        $response->assertRedirect(route('student.access'));
        $response->assertSessionHas('error', fn (string $message) => str_contains($message, 'Шикша'));
        $response->assertSessionHas('error_action', [
            'label' => 'Оформить подписку',
            'url' => route('membership.landing'),
        ]);
        $response->assertSessionHasErrors('tariff_id');
    }

    public function test_payment_create_refuses_before_creating_a_payment(): void
    {
        $response = $this->actingAs($this->student)->post(route('payment.create'), [
            'tariff_id' => $this->tariff->id,
            'oferta_accepted' => 1,
            'pd_consent' => 1,
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('tariff_id');
        $this->assertSame(0, Payment::count());
    }
}
