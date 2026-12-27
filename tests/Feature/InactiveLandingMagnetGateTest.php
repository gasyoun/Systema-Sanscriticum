<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\MarketingSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class InactiveLandingMagnetGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_landing_does_not_issue_its_magnet(): void
    {
        $this->configureMagnetBot();
        $landing = $this->magnetLanding(active: false);

        $this->get('/'.$landing->slug)->assertNotFound();

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->post('/leads/store', [
            'contact' => 'hidden-magnet@example.com',
            'landing_page_id' => $landing->id,
            'social' => '@hiddenmagnet',
        ])->assertNotFound();

        $this->assertDatabaseMissing('leads', ['email' => 'hidden-magnet@example.com']);
        $this->get(route('thank.you'))->assertDontSee('Secret Hidden Magnet');
    }

    public function test_active_landing_still_issues_its_magnet(): void
    {
        $this->configureMagnetBot();
        $landing = $this->magnetLanding(active: true);

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->post('/leads/store', [
            'contact' => 'open-magnet@example.com',
            'landing_page_id' => $landing->id,
            'social' => '@openmagnet',
        ])->assertRedirect(route('thank.you'));

        $lead = Lead::query()->where('email', 'open-magnet@example.com')->first();
        $this->assertNotNull($lead?->magnet_token);
        $this->get(route('thank.you'))
            ->assertOk()
            ->assertSee('Secret Hidden Magnet')
            ->assertSee($lead->magnet_token);
    }

    public function test_one_click_refuses_an_inactive_landing(): void
    {
        $landing = $this->magnetLanding(active: false);
        $user = User::factory()->create([
            'email' => 'one-click-gate@example.com',
            'phone' => '+79990001122',
        ]);

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->actingAs($user)->post('/leads/one-click', [
            'landing_page_id' => $landing->id,
        ])->assertNotFound();

        $this->assertSame(0, Lead::query()->where('landing_page_id', $landing->id)->count());
    }

    private function configureMagnetBot(): void
    {
        MarketingSetting::create([
            'magnet_delivery_mode' => 'page',
            'tg_bot_username' => 'magnetbot',
            'tg_bot_token' => 'tg-token',
        ]);
    }

    private function magnetLanding(bool $active): LandingPage
    {
        return LandingPage::create([
            'title' => 'Hidden Magnet Landing',
            'slug' => 'hidden-magnet-'.($active ? 'open' : 'closed'),
            'is_active' => $active,
            'lead_magnet_enabled' => true,
            'lead_magnet_file_path' => 'magnets/hidden-probe.pdf',
            'lead_magnet_title' => 'Secret Hidden Magnet',
        ]);
    }
}
