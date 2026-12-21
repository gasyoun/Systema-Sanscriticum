<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicPaymentFaqNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_returns_to_payment_and_access_after_signing_in_from_the_faq(): void
    {
        config(['features.cabinet_hybrid' => true]);
        Http::preventStrayRequests();
        $user = User::factory()->create(['is_admin' => false]);

        $this->get(route('faq.payment'))
            ->assertOk()
            ->assertSee('href="'.route('student.access').'"', false)
            ->assertSeeText('Войти в кабинет');

        $this->get(route('student.access'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', route('student.access'));

        $this->post(route('login.post'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('student.access'));

        $this->get(route('student.access'))->assertOk()->assertSeeText('Оплата и доступ');
    }

    public function test_signed_in_student_can_open_payment_and_access_directly_from_the_faq(): void
    {
        config(['features.cabinet_hybrid' => true]);
        Http::preventStrayRequests();

        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get(route('faq.payment'))
            ->assertOk()
            ->assertSee('href="'.route('student.access').'"', false)
            ->assertSeeText('Открыть «Оплата и доступ»');

        $this->get(route('student.access'))->assertOk()->assertSeeText('Оплата и доступ');
    }

    public function test_classic_cabinet_keeps_existing_link_instead_of_linking_to_a_disabled_page(): void
    {
        config(['features.cabinet_hybrid' => false]);

        $this->get(route('faq.payment'))
            ->assertOk()
            ->assertSee('href="'.route('login').'"', false)
            ->assertDontSee('href="'.route('student.access').'"', false)
            ->assertSeeText('Войти в кабинет');
    }
}
