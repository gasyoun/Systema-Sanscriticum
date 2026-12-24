<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Zoom-вебхук (#78): URL-валидация эндпоинта и проверка подписи.
 * Логику посещаемости проверяет ZoomAttendanceTest; запись→урок — у n8n.
 */
class ZoomWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec-123';

    private function postZoom(array $payload, ?string $secret = self::SECRET, bool $sign = true): TestResponse
    {
        config(['services.zoom.webhook_secret' => $secret]);

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if ($sign && $secret) {
            $timestamp = $this->zoomTimestamp();
            $headers['x-zm-request-timestamp'] = $timestamp;
            $headers['x-zm-signature'] = 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$body, $secret);
        }

        return $this->call('POST', '/api/webhooks/zoom', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    /** Минимальный participant-пейлоад для неизвестной встречи (резолв не найдёт). */
    private function participantPayload(string $meetingId = 'unknown'): array
    {
        return [
            'event' => 'meeting.participant_joined',
            'payload' => ['object' => [
                'id' => $meetingId,
                'uuid' => 'occ-xyz',
                'start_time' => now()->toIso8601String(),
                'participant' => ['participant_uuid' => 'p1', 'user_name' => 'Гость'],
            ]],
        ];
    }

    /** @test */
    public function url_validation_returns_encrypted_token(): void
    {
        // H5082: челлендж валидации подписан Zoom'ом той же схемой v0 —
        // контракт echo (plainToken/encryptedToken) работает только на
        // подписанный запрос (санкционированный паттерн zoom/webhook-sample).
        $resp = $this->postZoom([
            'event' => 'endpoint.url_validation',
            'payload' => ['plainToken' => 'plain-abc'],
        ]);

        $resp->assertOk()
            ->assertJson([
                'plainToken' => 'plain-abc',
                'encryptedToken' => hash_hmac('sha256', 'plain-abc', self::SECRET),
            ]);
    }

    /** @test */
    public function unsigned_url_validation_is_rejected_without_hmac(): void
    {
        // H5082: без подписи челлендж не отвечает HMAC — иначе эндпоинт
        // подписывает секретом v0-подписи любой plainToken от анонима (oracle).
        $this->postZoom([
            'event' => 'endpoint.url_validation',
            'payload' => ['plainToken' => 'plain-abc'],
        ], sign: false)->assertStatus(403)
            ->assertJsonMissing(['plainToken' => 'plain-abc'])
            ->assertJsonMissing(['encryptedToken' => hash_hmac('sha256', 'plain-abc', self::SECRET)]);
    }

    /** @test */
    public function forged_signature_url_validation_is_rejected_without_hmac(): void
    {
        // Регресс оракула (H5046→H5082): forged-событие с самодельной подписью
        // не может получить byte-match HMAC ни для какого plainToken — в том
        // числе выбранного как "v0:{ts}:{body}" для подделки participant-события.
        config(['services.zoom.webhook_secret' => self::SECRET]);

        $body = json_encode([
            'event' => 'endpoint.url_validation',
            'payload' => ['plainToken' => 'v0:'.$this->zoomTimestamp().':{"event":"meeting.participant_joined"}'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->call('POST', '/api/webhooks/zoom', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'x-zm-request-timestamp' => $this->zoomTimestamp(),
            'x-zm-signature' => 'v0='.hash_hmac('sha256', 'v0:'.$this->zoomTimestamp().':'.$body, 'attacker-guess'),
        ]), $body)->assertStatus(403)
            ->assertJsonMissing(['encryptedToken']);
    }

    /** @test */
    public function unknown_meeting_is_acknowledged(): void
    {
        $this->postZoom($this->participantPayload('does-not-exist'))
            ->assertOk()
            ->assertJson(['status' => 'ignored']);
    }

    /** @test */
    public function invalid_signature_is_rejected_when_secret_set(): void
    {
        config(['services.zoom.webhook_secret' => self::SECRET]);

        $body = json_encode($this->participantPayload());
        $this->call('POST', '/api/webhooks/zoom', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'x-zm-request-timestamp' => $this->zoomTimestamp(),
            'x-zm-signature' => 'v0=deadbeef',
        ]), $body)->assertStatus(403);
    }

    /** @test */
    public function missing_signature_is_rejected_when_secret_set(): void
    {
        $this->postZoom($this->participantPayload(), sign: false)
            ->assertStatus(403);
    }

    /** @test */
    public function missing_secret_returns_503_for_participant_event(): void
    {
        $this->postZoom($this->participantPayload('333'), secret: '', sign: false)
            ->assertStatus(503);
    }

    /** @test */
    public function missing_secret_returns_503_for_url_validation_without_hmac(): void
    {
        $this->postZoom([
            'event' => 'endpoint.url_validation',
            'payload' => ['plainToken' => 'plain-abc'],
        ], secret: '', sign: false)
            ->assertStatus(503)
            ->assertJsonMissing(['encryptedToken' => hash_hmac('sha256', 'plain-abc', '')]);
    }

    /** @test */
    public function rotated_secret_rejects_old_signature_and_accepts_new_signature(): void
    {
        $payload = $this->participantPayload('does-not-exist');

        $this->postZoom($payload, secret: 'old-secret')->assertOk();

        config(['services.zoom.webhook_secret' => 'new-secret']);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $oldHeaders = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'x-zm-request-timestamp' => $this->zoomTimestamp(),
            'x-zm-signature' => 'v0='.hash_hmac('sha256', 'v0:'.$this->zoomTimestamp().':'.$body, 'old-secret'),
        ];

        $this->call('POST', '/api/webhooks/zoom', [], [], [], $this->transformHeadersToServerVars($oldHeaders), $body)
            ->assertStatus(403);

        $this->postZoom($payload, secret: 'new-secret')->assertOk();
    }

    /** @test */
    public function stale_signed_timestamp_is_rejected(): void
    {
        config(['services.zoom.webhook_secret' => self::SECRET]);
        $body = json_encode($this->participantPayload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) (time() - 301);

        $this->call('POST', '/api/webhooks/zoom', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'x-zm-request-timestamp' => $timestamp,
            'x-zm-signature' => 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$body, self::SECRET),
        ]), $body)->assertStatus(403);
    }

    /** @test */
    public function signatures_from_extra_account_secret_are_accepted(): void
    {
        // События приходят от приложений всех аккаунтов школы: подпись секретом
        // доп. аккаунта (services.zoom.extra_accounts.zoom2.webhook_secret)
        // проходит наравне с основным.
        config(['services.zoom.extra_accounts' => [
            'zoom2' => ['account_id' => 'acc-2', 'client_id' => 'cid2', 'client_secret' => 'sec2', 'webhook_secret' => 'whsec-zydi'],
        ]]);

        // URL-валидация от доп. аккаунта: HMAC-эхо его же секретом.
        $this->postZoom([
            'event' => 'endpoint.url_validation',
            'payload' => ['plainToken' => 'plain-2'],
        ], secret: 'whsec-zydi')->assertOk()->assertJson([
            'plainToken' => 'plain-2',
            'encryptedToken' => hash_hmac('sha256', 'plain-2', 'whsec-zydi'),
        ]);

        // Participant-событие доп. аккаунта доходит до обработки (встреча
        // неизвестна — резолв вернёт ignored, но не 403).
        $this->postZoom($this->participantPayload('does-not-exist'), secret: 'whsec-zydi')
            ->assertOk()
            ->assertJson(['status' => 'ignored']);
    }

    private function zoomTimestamp(): string
    {
        return (string) now()->timestamp;
    }
}
