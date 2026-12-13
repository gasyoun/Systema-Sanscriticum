<?php

declare(strict_types=1);

namespace Tests\Feature\MiniApp;

use App\Models\MiniAppLaunch;
use App\Models\MiniAppToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MiniApp\LaunchSigning;
use Tests\TestCase;

/**
 * Telegram-вход мини-приложения: подпись initData, свежесть, replay,
 * авто-вход по users.telegram_id, отложенная привязка для непривязанных.
 */
class TelegramAuthTest extends TestCase
{
    use LaunchSigning;
    use RefreshDatabase;

    private const BOT_TOKEN = '123456:TEST-BOT-TOKEN';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.mini_app', true);
        config()->set('miniapp.tg.enabled', true);
        config()->set('miniapp.tg.bot_token', self::BOT_TOKEN);
        config()->set('miniapp.launch_ttl', 3600);
    }

    public function test_linked_user_is_logged_in_without_password(): void
    {
        $user = User::factory()->create(['telegram_id' => '12345']);

        $this->postJson('/app/session', [
            'platform' => 'tg',
            'data' => $this->tgInitData(self::BOT_TOKEN, 12345),
        ])
            ->assertOk()
            ->assertJsonPath('status', 'home')
            ->assertJsonStructure(['ok', 'status', 'token']);

        $this->assertAuthenticatedAs($user);
        $this->assertSame('tg', session('mini.platform'));

        $this->assertDatabaseHas('mini_app_launches', [
            'platform' => 'tg',
            'external_id' => '12345',
            'user_id' => $user->id,
            'outcome' => 'login',
        ]);
        $this->assertSame(1, MiniAppToken::query()->where('user_id', $user->id)->count());
    }

    public function test_unlinked_launch_asks_for_password_and_remembers_binding(): void
    {
        $this->postJson('/app/session', [
            'platform' => 'tg',
            'data' => $this->tgInitData(self::BOT_TOKEN, 12345),
        ])
            ->assertOk()
            ->assertJsonPath('status', 'login')
            ->assertJsonMissingPath('token');

        $this->assertGuest();
        $pending = session('mini.pending');
        $this->assertIsArray($pending);
        $this->assertSame('tg', $pending['platform']);
        $this->assertSame('12345', $pending['external_id']);

        $this->assertDatabaseHas('mini_app_launches', [
            'platform' => 'tg',
            'external_id' => '12345',
            'outcome' => 'anon',
        ]);
    }

    public function test_tampered_user_is_rejected(): void
    {
        $signed = $this->tgInitData(self::BOT_TOKEN, 111);
        $tampered = str_replace(
            rawurlencode(json_encode(['id' => 111, 'first_name' => 'Max'], JSON_THROW_ON_ERROR)),
            rawurlencode(json_encode(['id' => 222, 'first_name' => 'Max'], JSON_THROW_ON_ERROR)),
            $signed,
        );

        $this->assertNotSame($signed, $tampered);

        $this->postJson('/app/session', ['platform' => 'tg', 'data' => $tampered])
            ->assertStatus(401)
            ->assertJsonPath('ok', false);

        $this->assertGuest();
        $this->assertDatabaseHas('mini_app_launches', ['outcome' => 'reject']);
    }

    public function test_expired_launch_is_rejected(): void
    {
        $this->postJson('/app/session', [
            'platform' => 'tg',
            'data' => $this->tgInitData(self::BOT_TOKEN, 12345, authDate: time() - 7200),
        ])->assertStatus(401);

        $this->assertGuest();
    }

    public function test_replayed_query_id_is_rejected(): void
    {
        $user = User::factory()->create(['telegram_id' => '12345']);
        $data = $this->tgInitData(self::BOT_TOKEN, 12345, queryId: 'query-001');

        $this->postJson('/app/session', ['platform' => 'tg', 'data' => $data])
            ->assertOk()
            ->assertJsonPath('status', 'home');

        $this->assertAuthenticatedAs($user);

        $this->flushSession();

        $this->postJson('/app/session', ['platform' => 'tg', 'data' => $data])
            ->assertStatus(401)
            ->assertJsonPath('ok', false);

        $this->assertSame(1, MiniAppLaunch::query()->where('outcome', 'reject')->count());
    }

    public function test_platform_switch_off_returns_404(): void
    {
        config()->set('miniapp.tg.enabled', false);

        $this->postJson('/app/session', [
            'platform' => 'tg',
            'data' => $this->tgInitData(self::BOT_TOKEN, 12345),
        ])->assertNotFound();

        $this->assertGuest();
    }

    public function test_whole_contour_is_404_when_flag_off(): void
    {
        config()->set('features.mini_app', false);

        $this->get('/app')->assertNotFound();
        $this->postJson('/app/session', ['platform' => 'tg', 'data' => 'x=y'])
            ->assertNotFound();
    }
}
