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

    public function test_generic_form_hero_hides_only_its_closed_mobile_drawer_after_initialization(): void
    {
        $landing = LandingPage::create([
            'title' => 'Синтетическая форма',
            'slug' => 'promo-mobile-hero-form-drawer',
            'is_active' => true,
            'content' => [[
                'type' => 'new_hero_with_form',
                'data' => [
                    'title' => 'Синтетическая форма',
                    'form_title' => 'Поля тестового выдвижного блока',
                    'button_text' => 'Открыть тестовую форму',
                ],
            ]],
        ]);

        $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSee('Поля тестового выдвижного блока')
            ->assertSee('id="hero-name-input"', false)
            ->assertSee("isMobileFormOpen ? '' : 'max-lg:invisible max-lg:translate-y-full'", false);
    }
}
