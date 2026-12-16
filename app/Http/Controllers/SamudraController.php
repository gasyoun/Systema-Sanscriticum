<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MembershipTier;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ThreeTierOffer;
use App\Support\Roles;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * H8761 — Authenticated reverse-proxy + signed SSO to SamudraManthanam/web
 * («Пахтание океана»), gated on ClubEntitlement('additive_samudra') (Top).
 */
final class SamudraController extends Controller
{
    public function __invoke(Request $request, ClubEntitlement $entitlement, string $path = ''): Response
    {
        $user = $request->user();
        $offer = app(ThreeTierOffer::class);
        abort_unless($offer->surfacesVisibleFor($request->user()), 404);

        // H8790: в трёхплановом контуре Samudra — именно Арий, не «ранг 30».
        // Отдельный Professional (ранг 30) архив получает, но Samudra — нет.
        // Персонал сохраняет прежний контракт.
        $offerOn = $offer->enabled();
        $allowed = $offerOn
            ? (($user !== null && in_array($user->role, Roles::staff(), true))
                || $entitlement->hasEntitlingTier($user, MembershipTier::Top))
            : $entitlement->allows($user, 'additive_samudra');

        abort_unless($allowed, 403);

        $baseUrl = rtrim((string) config('services.samudra.url', 'http://127.0.0.1:8000'), '/');
        $secret = (string) config('services.samudra.proxy_secret', '');

        // H8790 cabinet sender: offer mode is fail-closed. No secret or a
        // non-loopback upstream means no request leaves this app at all.
        if ($offerOn && ($secret === '' || ! $this->isAllowlistedLoopbackUpstream($baseUrl))) {
            return $this->unavailable();
        }

        $cleanPath = ltrim($path, '/');
        $targetUrl = $cleanPath === '' ? $baseUrl.'/' : $baseUrl.'/'.$cleanPath;

        $query = $request->getQueryString();
        if (is_string($query) && $query !== '') {
            $targetUrl .= '?'.$query;
        }

        $method = strtoupper($request->method());
        $ts = (string) time();
        $headers = [
            'Accept' => (string) $request->header('Accept', '*/*'),
            'X-Systema-User-Id' => (string) $user->id,
            'X-Systema-User-Tier' => 'top',
            'X-Systema-Proxy-Timestamp' => $ts,
            'X-Forwarded-Prefix' => '/dvaram/samudra',
        ];

        if ($offerOn) {
            // H8790 signed cabinet request: the upstream never sees the raw
            // user id; the opaque ref is scoped to this secret and the
            // signature binds ref + timestamp + HTTP method.
            $opaqueRef = hash_hmac('sha256', 'cabinet-user|'.$user->id, $secret);

            $headers['X-Systema-Cabinet-Request'] = 'v1';
            $headers['X-Systema-User-Id'] = $opaqueRef;
            $headers['X-Systema-Proxy-Sig'] = hash_hmac('sha256', $opaqueRef.'|'.$ts.'|'.$method, $secret);
        } elseif ($secret !== '') {
            $headers['X-Systema-Proxy-Sig'] = hash_hmac('sha256', $user->id.'|'.$ts, $secret);
        }

        try {
            $pending = Http::timeout((int) config('services.samudra.timeout', 15))
                ->withHeaders($headers);

            if ($offerOn) {
                // H8790: the marked request must never be bounced to another
                // host by an upstream redirect, and it must bypass any HTTP
                // proxy inherited from the environment.
                $pending = $pending
                    ->withoutRedirecting()
                    ->withOptions(['proxy' => '']);
            }

            if ($method === 'POST') {
                $upstream = $pending->withBody($request->getContent(), (string) $request->header('Content-Type', 'application/json'))
                    ->post($targetUrl);
            } elseif ($method === 'HEAD') {
                $upstream = $pending->head($targetUrl);
            } else {
                $upstream = $pending->get($targetUrl);
            }
        } catch (Throwable) {
            return $this->unavailable();
        }

        // H8790: a marked request never relays an incomplete 3xx to the
        // browser, even when the upstream acknowledged it.
        if ($offerOn && $upstream->redirect()) {
            return $this->unavailable();
        }

        // H8790: content is only trusted when the allowlisted loopback
        // upstream explicitly confirms the cabinet request marker.
        if ($offerOn && (string) $upstream->header('X-Systema-Cabinet-Verified') !== 'v1') {
            return $this->unavailable();
        }

        $contentType = (string) ($upstream->header('Content-Type') ?? 'text/html; charset=utf-8');
        $body = $upstream->body();

        if (str_contains($contentType, 'text/html') || str_contains($contentType, 'javascript')) {
            $body = $this->rewriteRootPaths($body);
        }

        $responseHeaders = [
            'Content-Type' => $contentType,
            'X-Samudra-Proxy' => 'systema-top',
        ];

        if ($offerOn) {
            // Per-user cabinet content is never cacheable.
            $responseHeaders['Cache-Control'] = 'private, no-store';
        }

        return response($body, $upstream->status(), $responseHeaders);
    }

    private function unavailable(): Response
    {
        return response()->view('dvaram.samudra-unavailable', [], 503);
    }

    /**
     * H8790: the signed cabinet request is only allowed to the configured
     * same-host upstream, and that upstream must be a loopback literal.
     */
    private function isAllowlistedLoopbackUpstream(string $baseUrl): bool
    {
        $parts = parse_url($baseUrl);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        // H8790: no credentials, query or fragment in the configured base.
        foreach (['user', 'pass', 'query', 'fragment'] as $forbidden) {
            if (array_key_exists($forbidden, $parts)) {
                return false;
            }
        }

        // Only literal loopback hosts; no localhost DNS resolution.
        return in_array($scheme, ['http', 'https'], true)
            && in_array($host, ['127.0.0.1', '[::1]'], true);
    }

    private function rewriteRootPaths(string $payload): string
    {
        return strtr($payload, [
            'href="/' => 'href="/dvaram/samudra/',
            "href='/" => "href='/dvaram/samudra/",
            'src="/' => 'src="/dvaram/samudra/',
            "src='/" => "src='/dvaram/samudra/",
            'action="/' => 'action="/dvaram/samudra/',
            "action='/" => "action='/dvaram/samudra/",
            'fetch("/api/' => 'fetch("/dvaram/samudra/api/',
            "fetch('/api/" => "fetch('/dvaram/samudra/api/",
        ]);
    }
}
