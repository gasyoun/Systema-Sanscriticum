<?php

declare(strict_types=1);

namespace Tests\Feature\MiniApp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Каркас мини-приложения: вкладки рендерятся только при запуске из
 * мессенджера (mini.platform в сессии); обычный браузер не меняется.
 * Экран входа в мини-каркасе отвечает и не требует входа.
 */
class MiniChromeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.mini_app', true);
    }

    public function test_plain_browser_cabinet_has_no_mini_chrome(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('student.help'))
            ->assertOk()
            ->assertDontSee('mini-tabs');
    }

    public function test_messenger_session_gets_mini_chrome(): void
    {
        $user = User::factory()->create();

        $this->withSession(['mini.platform' => 'tg'])
            ->actingAs($user)
            ->get(route('student.help'))
            ->assertOk()
            ->assertSee('mini-tabs')
            ->assertSee(route('student.dashboard'), false)
            ->assertSee(route('mini.more'), false);
    }

    public function test_chrome_is_absent_even_with_session_when_flag_off(): void
    {
        config()->set('features.mini_app', false);
        $user = User::factory()->create();

        $this->withSession(['mini.platform' => 'tg'])
            ->actingAs($user)
            ->get(route('student.help'))
            ->assertOk()
            ->assertDontSee('mini-tabs');
    }

    public function test_entry_page_is_public(): void
    {
        $this->get('/app')
            ->assertOk()
            ->assertSee('самскрте')
            ->assertSee(route('mini.login'), false)
            ->assertSee(route('shop.index'), false);
    }

    public function test_more_page_requires_auth(): void
    {
        $this->get('/app/more')->assertRedirect(route('login'));

        $user = User::factory()->create();
        $this->actingAs($user)->get('/app/more')->assertOk()->assertSee('Поддержка');
    }
}
