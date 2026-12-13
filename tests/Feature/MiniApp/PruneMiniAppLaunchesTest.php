<?php

declare(strict_types=1);

namespace Tests\Feature\MiniApp;

use App\Models\MiniAppLaunch;
use App\Support\MiniApp\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prune журнала запусков: чистит только протухшее, свежее и будущее не трогает.
 */
class PruneMiniAppLaunchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_deletes_only_expired_rows(): void
    {
        MiniAppLaunch::query()->create([
            'platform' => Platform::Telegram->value,
            'external_id' => '123',
            'outcome' => 'login',
            'created_at' => now()->subDays(200),
        ]);
        $fresh = MiniAppLaunch::query()->create([
            'platform' => Platform::Vk->value,
            'external_id' => '456',
            'outcome' => 'anon',
            'created_at' => now()->subDays(5),
        ]);

        $this->artisan('miniapp:prune-launches', ['--days' => 90])
            ->expectsOutputToContain('удалено строк журнала запусков: 1')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('mini_app_launches', ['external_id' => '123']);
        $this->assertDatabaseHas('mini_app_launches', ['id' => $fresh->id]);
    }
}
