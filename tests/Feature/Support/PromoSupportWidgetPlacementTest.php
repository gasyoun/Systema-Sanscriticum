<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\LandingPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromoSupportWidgetPlacementTest extends TestCase
{
    use RefreshDatabase;

    public function test_opt_in_is_limited_to_one_guest_promo_and_disables_tracking_and_contacts(): void
    {
        foreach (['geography', 'other-course'] as $slug) {
            LandingPage::create([
                'slug' => $slug,
                'title' => 'Тест курса',
                'description' => 'Описание курса',
                'button_text' => 'Подробнее',
                'is_active' => true,
                'is_listed' => false,
                'content' => [['type' => 'hero_block', 'data' => ['title' => 'Тест курса']]],
            ]);
        }

        config(['support_promo_widget.geography_enabled' => false]);
        $this->get('/geography')->assertOk()->assertDontSee('id="scw-root"', false);

        config([
            'support_promo_widget.geography_enabled' => true,
            'features.support_visitor_presence' => true,
            'features.support_lead_capture' => true,
        ]);

        $this->get('/geography?utm_source=test')->assertOk()
            ->assertSee('id="scw-root"', false)
            ->assertSee('data-manual-open="1"', false)
            ->assertSee('data-presence="0"', false)
            ->assertSee('data-lead-capture="0"', false)
            ->assertDontSee('id="scw-email"', false)
            ->assertDontSee('id="scw-phone"', false);
        $this->get('/other-course')->assertOk()->assertDontSee('id="scw-root"', false);
        $this->get(route('shop.index'))->assertOk()->assertDontSee('id="scw-root"', false);
        $this->get('/')->assertOk()
            ->assertSee('data-presence="1"', false)
            ->assertSee('data-lead-capture="1"', false)
            ->assertDontSee('data-manual-open="1"', false);
        $this->actingAs(User::factory()->create())->get('/geography')->assertOk()
            ->assertDontSee('id="scw-root"', false);
    }
}
