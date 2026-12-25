<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Course;
use App\Models\MarketingSetting;
use App\Models\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class CatalogDepositPriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_buttons_show_the_configured_deposit_without_rounding_to_rubles(): void
    {
        Http::preventStrayRequests();
        MarketingSetting::updateOrCreate([], ['deposit_enabled' => true]);

        foreach (['0.49', '1250.75', '1200.00'] as $amount) {
            $course = Course::factory()->live()->create(['deposit_amount' => $amount]);
            Tariff::factory()->for($course)->create();
        }

        $this->get('/online')
            ->assertOk()
            ->assertSeeText('Забронировать за 0,49 ₽')
            ->assertSeeText('Забронировать за 1 250,75 ₽')
            ->assertSeeText('Забронировать за 1 200 ₽');
    }
}
