<?php

declare(strict_types=1);

namespace Tests\Feature\MiniApp;

use App\Models\User;
use App\Support\MiniApp\IdentityBinder;
use App\Support\MiniApp\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Support\MiniApp\LaunchSigning;
use Tests\TestCase;

/**
 * Привязка «пользователь мессенджера» ↔ «пользователь кабинета»:
 * пишем только в пустое поле, чужой id не перезаписываем, конфликт unique —
 * false + лог. Плюс сквозной путь «запуск → пароль → привязка».
 */
class BindingTest extends TestCase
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
    }

    public function test_bind_fills_empty_column(): void
    {
        $user = User::factory()->create(['telegram_id' => null]);

        $bound = app(IdentityBinder::class)->bind($user, Platform::Telegram, '12345');

        $this->assertTrue($bound);
        $this->assertSame('12345', $user->fresh()->telegram_id);
    }

    public function test_bind_same_value_is_noop(): void
    {
        $user = User::factory()->create(['telegram_id' => '12345']);

        $bound = app(IdentityBinder::class)->bind($user, Platform::Telegram, '12345');

        $this->assertTrue($bound);
        $this->assertSame('12345', $user->fresh()->telegram_id);
    }

    public function test_bind_never_overwrites_different_value(): void
    {
        Log::spy();
        $user = User::factory()->create(['telegram_id' => '11111']);

        $bound = app(IdentityBinder::class)->bind($user, Platform::Telegram, '22222');

        $this->assertFalse($bound);
        $this->assertSame('11111', $user->fresh()->telegram_id);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'miniapp.bind_conflict'
        );
    }

    public function test_bind_unique_conflict_fails_without_changes(): void
    {
        Log::spy();
        User::factory()->create(['telegram_id' => '22222']);
        $user = User::factory()->create(['telegram_id' => null]);

        $bound = app(IdentityBinder::class)->bind($user, Platform::Telegram, '22222');

        $this->assertFalse($bound);
        $this->assertNull($user->fresh()->telegram_id);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'miniapp.bind_conflict'
        );
    }

    public function test_password_login_binds_pending_launch(): void
    {
        $user = User::factory()->create(['telegram_id' => null]);

        // 1. Запуск из Telegram: привязки нет → status login + mini.pending.
        $this->postJson('/app/session', [
            'platform' => 'tg',
            'data' => $this->tgInitData(self::BOT_TOKEN, 12345),
        ])->assertJsonPath('status', 'login');

        // 2. Вход паролем в том же сеансе → привязка записывается.
        $this->post('/app/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect('/app');

        $this->assertAuthenticatedAs($user);
        $this->assertSame('12345', $user->fresh()->telegram_id);
        $this->assertSame('tg', session('mini.platform'));
    }

    public function test_password_login_without_pending_launch_does_not_bind(): void
    {
        $user = User::factory()->create(['telegram_id' => null]);

        $this->get('/app/login')->assertOk();

        $this->post('/app/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect('/app');

        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->fresh()->telegram_id);
    }

    public function test_wrong_password_does_not_bind_and_stays_guest(): void
    {
        $user = User::factory()->create(['telegram_id' => null]);

        $this->postJson('/app/session', [
            'platform' => 'tg',
            'data' => $this->tgInitData(self::BOT_TOKEN, 12345),
        ])->assertJsonPath('status', 'login');

        $this->post('/app/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull($user->fresh()->telegram_id);
    }
}
