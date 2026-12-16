<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;
use App\Support\Roles;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * H8790 — the Systema sending side of the signed cabinet request.
 *
 * Offer ON: no secret or a non-loopback upstream fails closed before any
 * request; the marked request carries an opaque user ref and a signature
 * bound to ref|timestamp|METHOD; unverified upstream content is discarded.
 * Offer OFF: the historical raw-id header, legacy signature and unchecked
 * upstream response stay byte-compatible.
 */
final class SamudraCabinetSenderTest extends MembershipTestCase
{
    private const UPSTREAM = 'http://127.0.0.1:8000';

    private const SECRET = 'cabinet-test-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
        config()->set('services.samudra.url', self::UPSTREAM);
        config()->set('services.samudra.proxy_secret', self::SECRET);
    }

    private function topUser(): User
    {
        $top = User::factory()->create();
        $this->payClub($top, 1, MembershipTier::Top);

        return $top;
    }

    private function verifiedResponse(string $body = 'Samudra OK'): PromiseInterface
    {
        return Http::response($body, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'X-Systema-Cabinet-Verified' => 'v1',
        ]);
    }

    private function assertPrivateNoStore(TestResponse $response): void
    {
        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
    }

    public function test_offer_mode_signs_opaque_user_ref_and_accepts_verified_upstream(): void
    {
        $top = $this->topUser();
        $guzzleOptions = null;

        Http::fake(function (HttpClientRequest $request, array $options) use (&$guzzleOptions) {
            $guzzleOptions = $options;

            return $this->verifiedResponse('<a href="/search">Samudra OK</a>');
        });

        $response = $this->actingAs($top)->get('/dvaram/samudra');

        $response->assertOk()
            ->assertSee('/dvaram/samudra/search', false);

        $this->assertPrivateNoStore($response);
        $this->assertIsArray($guzzleOptions);
        $this->assertArrayHasKey('proxy', $guzzleOptions);
        $this->assertSame('', $guzzleOptions['proxy']);
        $this->assertArrayHasKey('allow_redirects', $guzzleOptions);
        $this->assertFalse($guzzleOptions['allow_redirects']);

        $opaqueRef = hash_hmac('sha256', 'cabinet-user|'.$top->id, self::SECRET);

        Http::assertSent(function (HttpClientRequest $request) use ($top, $opaqueRef): bool {
            $timestamp = (string) ($request->header('X-Systema-Proxy-Timestamp')[0] ?? '');
            $signature = (string) ($request->header('X-Systema-Proxy-Sig')[0] ?? '');

            return $request->url() === self::UPSTREAM.'/'
                && $request->header('X-Systema-Cabinet-Request')[0] === 'v1'
                && $request->header('X-Systema-User-Id')[0] === $opaqueRef
                && $request->header('X-Systema-User-Id')[0] !== (string) $top->id
                && $request->header('X-Systema-User-Tier')[0] === 'top'
                && ctype_digit($timestamp)
                && abs(time() - (int) $timestamp) <= 5
                && $signature === hash_hmac(
                    'sha256',
                    $opaqueRef.'|'.$timestamp.'|'.strtoupper($request->method()),
                    self::SECRET,
                )
                && $signature === strtolower($signature);
        });
    }

    public function test_offer_mode_fails_closed_without_proxy_secret_before_upstream(): void
    {
        config()->set('services.samudra.proxy_secret', '');
        $top = $this->topUser();

        Http::fake();

        $this->actingAs($top)->get('/dvaram/samudra')->assertStatus(503);

        Http::assertNothingSent();
    }

    public function test_offer_mode_fails_closed_for_disallowed_upstream_base_urls_before_request(): void
    {
        $top = $this->topUser();

        Http::fake();

        $disallowed = [
            'https://cabinet-upstream.example',
            'http://localhost:8000',
            'http://user:pass@127.0.0.1:8000',
            'http://user@127.0.0.1:8000',
            'http://127.0.0.1:8000/?query=1',
            'http://127.0.0.1:8000/#fragment',
        ];

        foreach ($disallowed as $baseUrl) {
            config()->set('services.samudra.url', $baseUrl);

            $this->actingAs($top)->get('/dvaram/samudra')->assertStatus(503);
        }

        Http::assertNothingSent();
    }

    public function test_offer_mode_accepts_bracketed_ipv6_loopback_literal(): void
    {
        config()->set('services.samudra.url', 'http://[::1]:8000');
        $top = $this->topUser();

        Http::fake([
            'http://[::1]:8000/*' => $this->verifiedResponse(),
        ]);

        $response = $this->actingAs($top)->get('/dvaram/samudra');

        $response->assertOk();
        $this->assertPrivateNoStore($response);

        Http::assertSent(fn (HttpClientRequest $request): bool => $request->url() === 'http://[::1]:8000/');
    }

    public function test_offer_mode_rejects_upstream_content_without_exact_verified_v1(): void
    {
        $top = $this->topUser();

        foreach ([null, 'v0', 'V1', ' v1'] as $marker) {
            $headers = ['Content-Type' => 'text/html; charset=utf-8'];

            if ($marker !== null) {
                $headers['X-Systema-Cabinet-Verified'] = $marker;
            }

            Http::fake([
                '*' => Http::response('UPSTREAM-BODY-MUST-NOT-ESCAPE', 200, $headers),
            ]);

            $this->actingAs($top)->get('/dvaram/samudra')
                ->assertStatus(503)
                ->assertDontSee('UPSTREAM-BODY-MUST-NOT-ESCAPE', false);
        }
    }

    public function test_offer_mode_rejects_acknowledged_upstream_redirect_without_following_it(): void
    {
        $top = $this->topUser();

        Http::fake(function (HttpClientRequest $request) {
            if (str_ends_with($request->url(), '/next')) {
                return $this->verifiedResponse('FOLLOWED-INTERNAL');
            }

            return Http::response('REDIRECT-MARKER', 302, [
                'Location' => self::UPSTREAM.'/next',
                'Content-Type' => 'text/html; charset=utf-8',
                'X-Systema-Cabinet-Verified' => 'v1',
            ]);
        });

        $this->actingAs($top)->get('/dvaram/samudra')
            ->assertStatus(503)
            ->assertHeaderMissing('Location')
            ->assertDontSee('REDIRECT-MARKER', false)
            ->assertDontSee('FOLLOWED-INTERNAL', false);

        Http::assertSentCount(1);
    }

    public function test_offer_off_keeps_legacy_identity_and_accepts_unverified_upstream(): void
    {
        config()->set('features.membership_three_tier_offer', false);
        config()->set('features.membership_three_tier_surfaces', true);
        config()->set('services.samudra.proxy_secret', 'legacy-secret');

        $manager = User::factory()->create(['role' => Roles::MANAGER]);

        Http::fake([
            self::UPSTREAM.'/*' => Http::response('<a href="/search">Legacy OK</a>', 200, [
                'Content-Type' => 'text/html; charset=utf-8',
            ]),
        ]);

        $response = $this->actingAs($manager)->get('/dvaram/samudra');

        $response->assertOk()
            ->assertSee('/dvaram/samudra/search', false);

        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        Http::assertSent(function (HttpClientRequest $request) use ($manager): bool {
            $timestamp = (string) ($request->header('X-Systema-Proxy-Timestamp')[0] ?? '');

            return $request->header('X-Systema-User-Id')[0] === (string) $manager->id
                && empty($request->header('X-Systema-Cabinet-Request'))
                && $request->header('X-Systema-Proxy-Sig')[0]
                    === hash_hmac('sha256', $manager->id.'|'.$timestamp, 'legacy-secret');
        });
    }
}
