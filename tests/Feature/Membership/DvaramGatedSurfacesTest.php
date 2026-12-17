<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;
use App\Support\VisualDcsEntitlement;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class DvaramGatedSurfacesTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
    }

    public function test_free_user_is_blocked_from_club_and_top_surfaces(): void
    {
        $free = User::factory()->create();

        $this->actingAs($free)->get('/dvaram/concordance')->assertForbidden();
        $this->actingAs($free)->get('/dvaram/metodichki')->assertForbidden();
        $this->actingAs($free)->get('/dvaram/kosha')->assertForbidden();
        $this->actingAs($free)->get('/dvaram/samudra')->assertForbidden();
        $this->assertFalse(VisualDcsEntitlement::hasFullAccess($free));
    }

    public function test_club_user_gets_concordance_metodichki_kosha_and_visualdcs_but_not_samudra(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $this->actingAs($club)->get('/dvaram/concordance?q=visarga')->assertOk()->assertSee('Висарга');
        $this->actingAs($club)->get('/dvaram/metodichki')->assertOk()->assertSee('Бюлер');
        $this->actingAs($club)->get('/dvaram/metodichki/buhler-metodichka-buhler-companion-2026')->assertOk();
        $this->actingAs($club)->get('/dvaram/kosha?q=dharma')->assertOk()->assertSee('dharma');
        $this->actingAs($club)->get('/dvaram/samudra')->assertForbidden();
        $this->assertTrue(VisualDcsEntitlement::hasFullAccess($club));
    }

    public function test_kosha_filter_preserves_total_and_first_hundred_in_source_order(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $payload = json_decode(file_get_contents(resource_path('data/kosha_dictionary.json')), true, 512, JSON_THROW_ON_ERROR);
        $expected = array_values(array_filter($payload['items'], static fn (array $row): bool => in_array('MW', explode(' ', $row['dicts']), true)
            && (str_contains(mb_strtolower($row['iast']), 'a') || str_contains(mb_strtolower($row['slp1']), 'a'))
        ));
        $this->assertGreaterThan(100, count($expected));

        $this->actingAs($club)
            ->get('/dvaram/kosha?q=A&dict=mw')
            ->assertOk()
            ->assertViewHas('dict', 'MW')
            ->assertViewHas('matchCount', count($expected))
            ->assertViewHas('items', array_slice($expected, 0, 100));

        $this->get('/dvaram/kosha?q=not-a-lemma&dict=MW')
            ->assertOk()
            ->assertViewHas('matchCount', 0)
            ->assertViewHas('items', []);
    }

    public function test_concordance_cached_search_preserves_unicode_matches_and_lesson_filter(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);
        $this->actingAs($club);
        Cache::put('grammar-concordance:search-index:v1', ['version' => 'old', 'topics' => []], 60);

        $url = '/dvaram/concordance?q='.rawurlencode('ВИСАРГА');
        $cold = $this->get($url)->assertOk()->viewData('lessons');
        $this->assertNotEmpty($cold);
        $this->get($url)->assertOk()->assertViewHas('lessons', $cold);

        $lesson = (string) $cold[0]['lesson'];
        $this->get($url.'&lesson='.rawurlencode($lesson))
            ->assertOk()
            ->assertViewHas('lessons', array_values(array_filter(
                $cold,
                fn (array $row): bool => (string) $row['lesson'] === $lesson
            )));
        $this->get($url.'&lesson=nonexistent')->assertOk()->assertViewHas('lessons', []);
    }

    public function test_top_user_proxies_samudra_with_signed_headers(): void
    {
        $top = User::factory()->create();
        $this->payClub($top, 1, MembershipTier::Top);

        config()->set('services.samudra.url', 'http://127.0.0.1:8000');
        config()->set('services.samudra.proxy_secret', 'test-secret');

        Http::fake([
            'http://127.0.0.1:8000/*' => Http::response('<a href="/search">Samudra OK</a>', 200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'X-Systema-Cabinet-Verified' => 'v1',
            ]),
        ]);

        $response = $this->actingAs($top)->get('/dvaram/samudra');
        $response->assertOk()->assertSee('/dvaram/samudra/search', false);

        $opaqueRef = hash_hmac('sha256', 'cabinet-user|'.$top->id, 'test-secret');

        Http::assertSent(function (HttpClientRequest $req) use ($opaqueRef): bool {
            $ts = (string) ($req->header('X-Systema-Proxy-Timestamp')[0] ?? '');

            return $req->header('X-Systema-Cabinet-Request')[0] === 'v1'
                && $req->header('X-Systema-User-Id')[0] === $opaqueRef
                && $req->header('X-Systema-User-Tier')[0] === 'top'
                && ctype_digit($ts)
                && $req->header('X-Systema-Proxy-Sig')[0]
                    === hash_hmac('sha256', $opaqueRef.'|'.$ts.'|'.strtoupper($req->method()), 'test-secret');
        });
    }
}
