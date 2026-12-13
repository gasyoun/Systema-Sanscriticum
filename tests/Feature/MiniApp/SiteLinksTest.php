<?php

declare(strict_types=1);

namespace Tests\Feature\MiniApp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Волна W3: кнопки «Кабинет в мессенджере» в шапке витрины.
 * Флаг OFF = ноль байт; ссылки строятся только из config/miniapp.php.
 */
class SiteLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.mini_app', true);
        config()->set('miniapp.tg.enabled', true);
        config()->set('miniapp.tg.bot_username', '@samskrte_bot');
        config()->set('miniapp.vk.enabled', true);
        config()->set('miniapp.vk.app_id', '12345');
        config()->set('miniapp.max.enabled', true);
        config()->set('miniapp.max.bot_username', 'samskrte');
    }

    public function test_links_render_when_enabled_and_configured(): void
    {
        $this->view('miniapp.partials.site-links')
            ->assertSee('https://t.me/samskrte_bot/app?utm_source=site', false)
            ->assertSee('https://vk.com/app12345', false)
            ->assertSee('https://max.ru/samskrte?startapp=site_header', false);
    }

    public function test_flag_off_renders_nothing(): void
    {
        config()->set('features.mini_app', false);

        $this->view('miniapp.partials.site-links')
            ->assertDontSee('t.me/', false)
            ->assertDontSee('vk.com/app', false)
            ->assertDontSee('max.ru/', false);
    }

    public function test_unconfigured_platform_is_skipped(): void
    {
        config()->set('miniapp.vk.app_id', null);
        config()->set('miniapp.max.bot_username', null);

        $this->view('miniapp.partials.site-links')
            ->assertSee('https://t.me/samskrte_bot/app?utm_source=site', false)
            ->assertDontSee('vk.com/app', false)
            ->assertDontSee('max.ru/', false);
    }

    public function test_platform_switch_off_skips_platform(): void
    {
        config()->set('miniapp.tg.enabled', false);

        $this->view('miniapp.partials.site-links')
            ->assertDontSee('t.me/', false)
            ->assertSee('https://vk.com/app12345', false);
    }
}
