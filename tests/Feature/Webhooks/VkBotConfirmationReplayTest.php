<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Models\MarketingSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VkBotConfirmationReplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.vk.confirm_code' => 'vk-bot-confirm-code',
            'services.vk.callback_secret' => 'vksecret',
        ]);
        MarketingSetting::flushCached();
    }

    public function test_first_confirmation_returns_the_code_without_a_secret(): void
    {
        $response = $this->post('/api/vk-webhook', ['type' => 'confirmation']);

        $response->assertOk();
        $this->assertSame('vk-bot-confirm-code', $response->getContent());
        $this->assertNotNull(MarketingSetting::query()->first()?->vk_bot_confirmation_completed_at);
    }

    public function test_later_confirmation_does_not_return_the_code(): void
    {
        MarketingSetting::query()->create([
            'vk_bot_confirmation_completed_at' => now(),
        ]);
        MarketingSetting::flushCached();

        $response = $this->post('/api/vk-webhook', ['type' => 'confirmation']);

        $response->assertForbidden();
        $this->assertStringNotContainsString('vk-bot-confirm-code', $response->getContent());
    }

    public function test_message_webhook_still_requires_the_callback_secret(): void
    {
        MarketingSetting::query()->create([
            'vk_bot_confirmation_completed_at' => now(),
        ]);

        $this->post('/api/vk-webhook', [
            'type' => 'message_new',
            'secret' => 'wrong',
            'object' => ['message' => ['from_id' => 1, 'text' => 'нет']],
        ])->assertForbidden();
    }
}
