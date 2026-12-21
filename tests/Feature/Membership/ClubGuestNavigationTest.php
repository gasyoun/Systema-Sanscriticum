<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ClubGuestNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Course::factory()->create(['slug' => (string) config('membership.club.course_slug', 'club')]);

        config([
            'features.club_membership' => true,
            'features.membership_three_tier_offer' => true,
        ]);
    }

    public function test_free_action_offers_sign_in_when_guest_registration_is_closed(): void
    {
        config(['features.guest_registration' => false]);

        $this->assertFreeLoginAction('Войти в кабинет');
        $this->get('/login')->assertOk()->assertDontSee('Зарегистрироваться бесплатно');
    }

    public function test_free_action_still_offers_account_creation_when_guest_registration_is_open(): void
    {
        config(['features.guest_registration' => true]);

        $this->assertFreeLoginAction('Завести бесплатный кабинет');
        $this->get('/login')->assertOk()->assertSee('Зарегистрироваться бесплатно');
    }

    private function assertFreeLoginAction(string $label): void
    {
        $this->assertGuest();
        $html = $this->get('/klub')->assertOk()->assertViewIs('shop.club-three-tier')->getContent();

        $this->assertSame(1, preg_match('~<a class="kl-btn kl-btn--ghost" href="([^"]+)">\s*([^<>]+?)\s*</a>~u', $html, $match));
        $this->assertSame(route('login'), $match[1]);
        $this->assertSame($label, $match[2]);
    }
}
