<?php

declare(strict_types=1);

namespace Tests\Feature\MiniApp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * VK-вход мини-приложения. Вектор подписи взят из официальной документации
 * (https://dev.vk.ru/ru/development/launch/launch-params-sign, JS/Node-пример —
 * тот же URL, знак htQFd...): параметры `vk_*`, отсортированные по ключу,
 * http_build_query → HMAC-SHA256 → base64url. Первый (PHP-)пример той же
 * страницы несёт устаревший sign и не воспроизводится ни одной канонизацией.
 */
class VkAuthTest extends TestCase
{
    use RefreshDatabase;

    private const SECURE_KEY = 'wvl68m4dR1UpLrVRli';

    private const APP_ID = '6736218';

    private const DOC_QUERY = 'vk_user_id=494075&vk_app_id=6736218&vk_is_app_user=1'
        .'&vk_are_notifications_enabled=1&vk_language=ru&vk_access_token_settings='
        .'&vk_platform=android&sign=htQFduJpLxz7ribXRZpDFUH-XEUhC9rBPTJkjUFEkRA';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.mini_app', true);
        config()->set('miniapp.vk.enabled', true);
        config()->set('miniapp.vk.app_id', self::APP_ID);
        config()->set('miniapp.vk.secure_key', self::SECURE_KEY);
    }

    public function test_documentation_vector_logs_in_linked_user(): void
    {
        $user = User::factory()->create(['vk_id' => '494075']);

        $this->postJson('/app/session', ['platform' => 'vk', 'data' => self::DOC_QUERY])
            ->assertOk()
            ->assertJsonPath('status', 'home');

        $this->assertAuthenticatedAs($user);
        $this->assertSame('vk', session('mini.platform'));
    }

    public function test_unlinked_vk_launch_asks_for_password(): void
    {
        $this->postJson('/app/session', ['platform' => 'vk', 'data' => self::DOC_QUERY])
            ->assertOk()
            ->assertJsonPath('status', 'login');

        $this->assertGuest();
    }

    public function test_tampered_user_id_is_rejected(): void
    {
        $tampered = str_replace('vk_user_id=494075', 'vk_user_id=494076', self::DOC_QUERY);

        $this->postJson('/app/session', ['platform' => 'vk', 'data' => $tampered])
            ->assertStatus(401);

        $this->assertGuest();
    }

    public function test_foreign_app_id_is_rejected(): void
    {
        config()->set('miniapp.vk.app_id', '999999');

        $this->postJson('/app/session', ['platform' => 'vk', 'data' => self::DOC_QUERY])
            ->assertStatus(401);

        $this->assertGuest();
    }

    public function test_platform_switch_off_returns_404(): void
    {
        config()->set('miniapp.vk.enabled', false);

        $this->postJson('/app/session', ['platform' => 'vk', 'data' => self::DOC_QUERY])
            ->assertNotFound();
    }
}
