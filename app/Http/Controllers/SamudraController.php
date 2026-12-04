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
        abort_unless(app(ThreeTierOffer::class)->surfacesVisibleFor($request->user()), 404);

        // H8790: в трёхплановом контуре Samudra — именно Арий, не «ранг 30».
        // Отдельный Professional (ранг 30) архив получает, но Samudra — нет.
        // Персонал сохраняет прежний контракт.
        $offerOn = app(ThreeTierOffer::class)->enabled();
        $allowed = $offerOn
            ? (($user !== null && in_array($user->role, Roles::staff(), true))
                || $entitlement->hasEntitlingTier($user, MembershipTier::Top))
            : $entitlement->allows($user, 'additive_samudra');

        abort_unless($allowed, 403);

        $baseUrl = rtrim((string) config('services.samudra.url', 'http://127.0.0.1:8000'), '/');
        $cleanPath = ltrim($path, '/');
        $targetUrl = $cleanPath === '' ? $baseUrl.'/' : $baseUrl.'/'.$cleanPath;

        $query = $request->getQueryString();
        if (is_string($query) && $query !== '') {
            $targetUrl .= '?'.$query;
        }

        $ts = (string) time();
        $headers = [
            'Accept' => (string) $request->header('Accept', '*/*'),
            'X-Systema-User-Id' => (string) $user->id,
            'X-Systema-User-Tier' => 'top',
            'X-Systema-Proxy-Timestamp' => $ts,
            'X-Forwarded-Prefix' => '/dvaram/samudra',
        ];

        $secret = (string) config('services.samudra.proxy_secret', '');
        if ($secret !== '') {
            $headers['X-Systema-Proxy-Sig'] = hash_hmac('sha256', $user->id.'|'.$ts, $secret);
        }

        try {
            $pending = Http::timeout((int) config('services.samudra.timeout', 15))
                ->withHeaders($headers);

            $method = strtoupper($request->method());
            if ($method === 'POST') {
                $upstream = $pending->withBody($request->getContent(), (string) $request->header('Content-Type', 'application/json'))
                    ->post($targetUrl);
            } elseif ($method === 'HEAD') {
                $upstream = $pending->head($targetUrl);
            } else {
                $upstream = $pending->get($targetUrl);
            }
        } catch (Throwable) {
            return response()->view('dvaram.samudra-unavailable', [], 503);
        }

        $contentType = (string) ($upstream->header('Content-Type') ?? 'text/html; charset=utf-8');
        $body = $upstream->body();

        if (str_contains($contentType, 'text/html') || str_contains($contentType, 'javascript')) {
            $body = $this->rewriteRootPaths($body);
        }

        return response($body, $upstream->status(), [
            'Content-Type' => $contentType,
            'X-Samudra-Proxy' => 'systema-top',
        ]);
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
