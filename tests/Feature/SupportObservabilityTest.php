<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\SupportObservability;
use App\Models\SupportAiReplyEvent;
use App\Models\SupportDailyRollup;
use App\Models\TelegramSupportAccount;
use App\Models\TelegramSupportChat;
use App\Models\TelegramSupportMessage;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SupportObservabilityTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function page_is_hidden_when_feature_flag_is_off(): void
    {
        config(['features.support_observability' => false]);
        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $this->actingAs($admin);

        $this->assertFalse(SupportObservability::canAccess());
    }

    /** @test */
    public function page_is_hidden_for_non_admin_even_with_flag_on(): void
    {
        config(['features.support_observability' => true]);
        $student = User::factory()->create();
        $this->actingAs($student);

        $this->assertFalse(SupportObservability::canAccess());
    }

    /**
     * Пометка о провале доставки (delivery_failed_at, 15-08-2026) — это уточнение
     * о ЖДУЩЕМ сообщении, а не отдельное состояние. Если будущий рефакторинг
     * «услужливо» перекинет pending_delivery в false при падении, дашборд начнёт
     * рапортовать 100 % доставки на недоставленных ответах. Пусть падает тест.
     *
     * @test
     */
    public function a_failed_delivery_marker_does_not_change_the_pending_count(): void
    {
        config(['features.support_observability' => true]);

        $account = TelegramSupportAccount::create(['name' => 'support-fail', 'is_enabled' => true]);
        $chat = TelegramSupportChat::create(['telegram_chat_id' => 777002]);

        TelegramSupportMessage::create([
            'telegram_support_account_id' => $account->id,
            'telegram_support_chat_id' => $chat->id,
            'telegram_chat_id' => $chat->telegram_chat_id,
            'telegram_message_id' => -1,
            'direction' => 'outgoing',
            'role' => 'human',
            'raw_payload' => [
                'pending_delivery' => true,
                'delivery_failed_at' => now()->toIso8601String(),
                'delivery_error' => 'has timed out',
            ],
            'sent_at' => now()->subHour(),
        ]);

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $report = (new SupportObservability)->report();

        $this->assertSame(1, $report['delivery']['tracked']);
        $this->assertSame(1, $report['delivery']['pending']);
        $this->assertSame(0, $report['delivery']['delivered']);
        $this->assertSame(0.0, $report['delivery']['rate']);
    }

    /** @test */
    public function metrics_compute_and_page_renders_for_admin(): void
    {
        config(['features.support_observability' => true]);

        $account = TelegramSupportAccount::create([
            'name' => 'support-main',
            'is_enabled' => true,
            'last_successful_sync_at' => now()->subMinutes(3),
        ]);
        $staleAccount = TelegramSupportAccount::create([
            'name' => 'support-stale',
            'is_enabled' => true,
            'last_successful_sync_at' => now()->subHours(2),
            'last_sync_error' => 'FLOOD_WAIT',
        ]);

        $chat = TelegramSupportChat::create(['telegram_chat_id' => 777001]);

        // Доставка: 2 доставленных + 1 зависшее pending + 1 без трекинга.
        foreach ([
            ['telegram_message_id' => 1, 'raw_payload' => ['pending_delivery' => false, 'via' => 'helpdesk_unified_reply']],
            ['telegram_message_id' => 2, 'raw_payload' => ['pending_delivery' => false, 'via' => 'helpdesk_unified_reply']],
            ['telegram_message_id' => 3, 'raw_payload' => ['pending_delivery' => true, 'via' => 'helpdesk_unified_reply']],
            ['telegram_message_id' => 4, 'raw_payload' => null],
        ] as $fields) {
            TelegramSupportMessage::create($fields + [
                'telegram_support_account_id' => $account->id,
                'telegram_support_chat_id' => $chat->id,
                'telegram_chat_id' => $chat->telegram_chat_id,
                'direction' => 'outgoing',
                'role' => 'human',
                'sent_at' => now()->subDay(),
            ]);
        }

        SupportDailyRollup::create([
            'telegram_support_chat_id' => $chat->id,
            'conversation_date' => now()->subDay()->toDateString(),
            'incoming_count' => 5,
            'outgoing_count' => 4,
            'is_unanswered' => false,
            'first_response_seconds' => 600,
        ]);
        SupportDailyRollup::create([
            'telegram_support_chat_id' => $chat->id,
            'conversation_date' => now()->toDateString(),
            'incoming_count' => 2,
            'outgoing_count' => 0,
            'is_unanswered' => true,
        ]);

        SupportAiReplyEvent::create(['event_type' => 'suggested', 'meta' => []]);
        SupportAiReplyEvent::create([
            'event_type' => 'suggested',
            'meta' => [
                'model' => 'deepseek/deepseek-chat',
                'usage' => ['prompt_tokens' => 1_000_000, 'completion_tokens' => 500_000],
            ],
        ]);
        SupportAiReplyEvent::create(['event_type' => 'answer_accepted', 'meta' => []]);

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $this->assertTrue(SupportObservability::canAccess());

        $report = (new SupportObservability)->report();

        $accounts = $report['accounts']->keyBy(fn (array $row) => $row['account']->name);
        $this->assertFalse($accounts['support-main']['is_stale']);
        $this->assertTrue($accounts['support-stale']['is_stale']);
        $this->assertNotNull($accounts['support-main']['lag_minutes']);

        $this->assertSame(4, $report['delivery']['outgoing_total']);
        $this->assertSame(3, $report['delivery']['tracked']);
        $this->assertSame(2, $report['delivery']['delivered']);
        $this->assertSame(1, $report['delivery']['pending']);
        $this->assertSame(66.7, $report['delivery']['rate']);

        $this->assertSame(2, $report['rollup']['conversations']);
        $this->assertSame(1, $report['rollup']['unanswered']);
        $this->assertSame(600, $report['rollup']['avg_first_response_seconds']);
        $this->assertSame(7, $report['rollup']['incoming']);
        $this->assertSame(4, $report['rollup']['outgoing']);

        $this->assertSame(3, $report['llm']['total']);
        $this->assertSame(2, $report['llm']['by_type']['suggested']);
        $this->assertSame(1, $report['llm']['priced_events']);
        $this->assertSame(0.6003, $report['llm']['spend_usd']);

        Livewire::test(SupportObservability::class)
            ->assertOk()
            ->assertSee('support-main')
            ->assertSee('support-stale')
            ->assertSee('FLOOD_WAIT')
            ->assertSee('0.6003');
    }

    public function test_conversation_rollup_groups_channels_and_preserves_weighted_response_time_on_get(): void
    {
        config(['features.support_observability' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->freezeTime();
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        $rows = [];
        for ($copy = 0; $copy < 60; $copy++) {
            foreach ([
                [SupportDailyRollup::CHANNEL_WEB, 4, 3, false, false, 240],
                [SupportDailyRollup::CHANNEL_TELEGRAM, 3, 1, false, false, 0],
                [SupportDailyRollup::CHANNEL_TELEGRAM, 5, 4, false, false, 120],
                [SupportDailyRollup::CHANNEL_TELEGRAM, 2, 0, true, true, null],
                [SupportDailyRollup::CHANNEL_VK, 1, 0, true, false, null],
            ] as [$channel, $incoming, $outgoing, $unanswered, $overdue, $seconds]) {
                $rows[] = [
                    'channel' => $channel,
                    'conversation_date' => now()->subDays(14)->toDateString(),
                    'incoming_count' => $incoming,
                    'outgoing_count' => $outgoing,
                    'is_unanswered' => $unanswered,
                    'unresolved_after_hours' => $overdue,
                    'first_response_seconds' => $seconds,
                ];
            }
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('support_daily_rollups')->insert($chunk);
        }
        SupportDailyRollup::create([
            'channel' => SupportDailyRollup::CHANNEL_WEB,
            'conversation_date' => now()->subDays(15)->toDateString(),
            'incoming_count' => 999,
            'first_response_seconds' => 9999,
        ]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->actingAs($admin)->get('/admin/telegram-support/support-observability');
            $rollupReads = array_values(preg_grep(
                '/^\s*select\b.*\bfrom\s+["\x60]?support_daily_rollups\b/is',
                array_column(DB::getQueryLog(), 'query'),
            ));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertOk()->assertSee('Разговоры поддержки (14 дн.)');
        $page = new Crawler($response->getContent());

        $rendered = $page->filterXPath('//table[.//th[normalize-space(.)="Канал"]]/tbody/tr')
            ->each(fn (Crawler $row): array => $row->filter('td')->each(fn (Crawler $cell): string => $cell->text()));
        $this->assertSame([
            ['Кабинет', '60', '0 (0%)', '4 мин', '240', '180', '0'],
            ['Telegram', '180', '60 (33.3%)', '1 мин', '600', '300', '60'],
            ['ВКонтакте', '60', '60 (100%)', '—', '60', '0', '0'],
        ], $rendered);

        $this->assertSame('300', $page->filterXPath('//div[normalize-space(.)="разговоров"]/preceding-sibling::div[1]')->text());
        $this->assertSame('120', $page->filterXPath('//div[normalize-space(.)="без ответа (40%)"]/preceding-sibling::div[1]')->text());
        $this->assertSame('2 мин', $page->filterXPath('//div[normalize-space(.)="средний первый ответ"]/preceding-sibling::div[1]')->text());
        $this->assertCount(1, $rollupReads);
        $this->assertStringContainsString('group by', strtolower($rollupReads[0]));
        Queue::assertNothingPushed();
    }
}
