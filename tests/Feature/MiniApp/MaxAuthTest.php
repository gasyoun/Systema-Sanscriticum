<?php

declare(strict_types=1);

namespace Tests\Feature\MiniApp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MiniApp\LaunchSigning;
use Tests\TestCase;

/**
 * MAX-вход мини-приложения: подпись WebAppData (дубликаты параметров запрещены,
 * значения декодируются перед подписью — dev.max.ru/docs/webapps/validation).
 */
class MaxAuthTest extends TestCase
{
    use LaunchSigning;
    use RefreshDatabase;

    private const BOT_TOKEN = '999999:TEST-MAX-BOT';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.mini_app', true);
        config()->set('miniapp.max.enabled', true);
        config()->set('miniapp.max.bot_token', self::BOT_TOKEN);
        config()->set('miniapp.launch_ttl', 3600);
    }

    public function test_linked_user_is_logged_in(): void
    {
        $user = User::factory()->create(['max_user_id' => '67890']);

        $this->postJson('/app/session', [
            'platform' => 'max',
            'data' => $this->maxWebAppData(self::BOT_TOKEN, 67890),
        ])
            ->assertOk()
            ->assertJsonPath('status', 'home');

        $this->assertAuthenticatedAs($user);
        $this->assertSame('max', session('mini.platform'));
    }

    public function test_tampered_user_is_rejected(): void
    {
        $signed = $this->maxWebAppData(self::BOT_TOKEN, 67890);
        $tampered = str_replace(
            rawurlencode(json_encode(['id' => 67890, 'first_name' => 'Max'], JSON_THROW_ON_ERROR)),
            rawurlencode(json_encode(['id' => 11111, 'first_name' => 'Max'], JSON_THROW_ON_ERROR)),
            $signed,
        );

        $this->assertNotSame($signed, $tampered);

        $this->postJson('/app/session', ['platform' => 'max', 'data' => $tampered])
            ->assertStatus(401);

        $this->assertGuest();
    }

    public function test_duplicated_hash_parameter_is_rejected(): void
    {
        $data = $this->maxWebAppData(self::BOT_TOKEN, 67890).'&hash=deadbeef';

        $this->postJson('/app/session', ['platform' => 'max', 'data' => $data])
            ->assertStatus(401);

        $this->assertGuest();
    }

    public function test_expired_launch_is_rejected(): void
    {
        $this->postJson('/app/session', [
            'platform' => 'max',
            'data' => $this->maxWebAppData(self::BOT_TOKEN, 67890, authDate: time() - 7200),
        ])->assertStatus(401);
    }

    public function test_platform_switch_off_returns_404(): void
    {
        config()->set('miniapp.max.enabled', false);

        $this->postJson('/app/session', [
            'platform' => 'max',
            'data' => $this->maxWebAppData(self::BOT_TOKEN, 67890),
        ])->assertNotFound();
    }
}
