<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PromoMobileHeroDrawerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_promo_hero_hides_only_its_closed_mobile_drawer(): void
    {
        $title = 'Введение в сравнительную грамматику санскрита и чтение классических текстов';
        $landing = LandingPage::create([
            'title' => 'Открытая синтетическая посадочная',
            'slug' => 'promo-mobile-hero-drawer',
            'is_active' => true,
            'content' => [[
                'type' => 'new_paribok_hero',
                'data' => ['title' => $title],
            ]],
        ]);

        $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSeeInOrder([$title, 'ХОЧУ НА КУРС'])
            ->assertSee("isMobileFormOpen ? 'translate-y-0' : 'max-lg:invisible translate-y-full lg:translate-y-0'", false);
    }
}
