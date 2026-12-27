<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\MarketingSetting;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class OneClickLeadTokenGateTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'victimtok12';

    private function statusLanding(): LandingPage
    {
        MarketingSetting::create([
            'tg_bot_username' => 'gate_bot',
            'tg_bot_token' => '111:token',
        ]);
        MarketingSetting::flushCached();

        return LandingPage::create([
            'title' => 'Лист ожидания',
            'slug' => 'one-click-token-gate',
            'is_active' => true,
            'content' => [['type' => 'status_block', 'data' => ['course_family' => 'gate-family']]],
        ]);
    }

    public function test_checkout_session_with_a_lead_email_does_not_receive_that_lead_token(): void
    {
        $landing = $this->statusLanding();
        $lead = Lead::create([
            'name' => 'Жертва',
            'contact' => 'lead-owner@example.test',
            'email' => 'lead-owner@example.test',
            'landing_page_id' => $landing->id,
            'magnet_channel' => 'telegram',
            'magnet_token' => self::TOKEN,
        ]);

        $course = Course::factory()->create();
        $group = Group::factory()->create();
        $course->groups()->attach($group->id);
        $tariff = Tariff::factory()->for($course)->create(['price' => 1000, 'is_active' => true]);

        Http::fake([
            '*' => Http::response([
                'Data' => ['paymentLink' => 'https://pay.tochka/gate', 'paymentLinkId' => 'pl_gate'],
            ], 200),
        ]);

        $this->post(route('payment.create'), [
            'oferta_accepted' => '1',
            'pd_consent' => '1',
            'tariff_id' => $tariff->id,
            'name' => 'Иван',
            'surname' => 'Иванов',
            'city' => 'Москва',
            'email' => 'lead-owner@example.test',
        ])->assertRedirect('https://pay.tochka/gate');

        $this->assertAuthenticated();
        $this->assertNull(User::where('email', 'lead-owner@example.test')->value('email_verified_at'));

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->post('/leads/one-click', ['landing_page_id' => $landing->id])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionMissing('status_connect_links');

        $this->assertSame(self::TOKEN, $lead->fresh()->magnet_token);
        $this->assertNull($lead->fresh()->user_id);
    }

    public function test_owner_repeat_one_click_still_receives_own_connect_links(): void
    {
        $landing = $this->statusLanding();
        $user = User::factory()->create([
            'email' => 'owner-click@example.test',
            'telegram_username' => 'ownerclick',
        ]);

        RateLimiter::clear('lead-submit:127.0.0.1');
        $this->actingAs($user)->post('/leads/one-click', ['landing_page_id' => $landing->id])
            ->assertSessionHas('status_connect_links');

        $lead = Lead::where('user_id', $user->id)->where('landing_page_id', $landing->id)->firstOrFail();
        $token = $lead->magnet_token;
        $this->assertNotNull($token);

        RateLimiter::clear('lead-submit:127.0.0.1');
        $response = $this->actingAs($user)->post('/leads/one-click', ['landing_page_id' => $landing->id]);
        $response->assertSessionHas('status_connect_links', function ($links) use ($token): bool {
            return is_array($links) && str_contains(json_encode($links) ?: '', $token);
        });
    }
}
