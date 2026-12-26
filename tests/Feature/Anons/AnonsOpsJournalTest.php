<?php

declare(strict_types=1);

namespace Tests\Feature\Anons;

use App\Models\AnonsLinkClick;
use App\Models\AnonsPlacement;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * H6095: anons:ops journal-add / journal-fill / journal-list — машинный
 * журнал размещений. Ключи и UTM выводятся из config/tracked_links.php
 * (в тестах — фикстурный набор + один canary на реальных ключах up26).
 */
final class AnonsOpsJournalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tracked_links.links', [
            'up26-ors-c' => [
                'destination' => '/webinar-upanishady-2026',
                'utm' => [
                    'utm_source' => 'telegram_samskrte',
                    'utm_medium' => 'owned_channel',
                    'utm_campaign' => 'upanishady_webinar_oct_2026',
                    'utm_content' => 'u26_c',
                    'utm_term' => 'philosophy',
                ],
            ],
            'up26-ors-p' => [
                'destination' => '/k/tolkovaniia-upanisad-2-potok-2026',
                'utm' => [
                    'utm_source' => 'telegram_samskrte',
                    'utm_medium' => 'owned_channel',
                    'utm_campaign' => 'upanishady_webinar_oct_2026',
                    'utm_content' => 'u26_p',
                    'utm_term' => 'philosophy',
                ],
            ],
        ]);
    }

    public function test_journal_add_derives_placement_from_config(): void
    {
        $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'up26-ors-c'])
            ->assertExitCode(0);

        $row = AnonsPlacement::query()->where('link', 'up26-ors-c')->firstOrFail();
        $this->assertSame('up26', $row->campaign);
        $this->assertSame('c', $row->creative);
        $this->assertSame('ors', $row->channel);
        $this->assertSame('/webinar-upanishady-2026', $row->destination);
        $this->assertSame('u26_c', $row->utm['utm_content']);
    }

    public function test_journal_add_is_idempotent_by_link(): void
    {
        foreach ([1, 2] as $run) {
            $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'up26-ors-p'])
                ->assertExitCode(0);
        }

        $this->assertSame(1, AnonsPlacement::query()->where('link', 'up26-ors-p')->count());
    }

    public function test_journal_add_accepts_the_inst_channel_key(): void
    {
        // D20: @institutsanskrita — код inst (sl25-inst-p, series26); до правки команда его не разбирала.
        config()->set('tracked_links.links', array_merge(config('tracked_links.links'), [
            'sl25-inst-p' => [
                'destination' => '/k/sanskritskaia-literatura-2025',
                'utm' => [
                    'utm_source' => 'telegram_institutsanskrita',
                    'utm_medium' => 'owned_channel',
                    'utm_campaign' => 'sanskritskaia_literatura_recorded',
                    'utm_content' => 'sl25_p',
                    'utm_term' => 'literature',
                ],
            ],
        ]));

        $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'sl25-inst-p', '--kind' => 'обычное'])
            ->assertExitCode(0);

        $row = AnonsPlacement::query()->where('link', 'sl25-inst-p')->firstOrFail();
        $this->assertSame('sl25', $row->campaign);
        $this->assertSame('p', $row->creative);
        $this->assertSame('inst', $row->channel);
        $this->assertSame('обычное', $row->kind);
        $this->assertSame('telegram_institutsanskrita', $row->utm['utm_source']);

        // Массовая форма (--campaign) раньше обрывалась на первом inst-ключе кампании.
        $this->artisan('anons:ops', ['op' => 'journal-add', '--campaign' => 'sl25', '--kind' => 'обычное'])
            ->assertExitCode(0);
        $this->assertSame(1, AnonsPlacement::query()->where('campaign', 'sl25')->count());
    }

    public function test_journal_add_accepts_the_reels_platform_channel_keys(): void
    {
        // yt/rt/vkv — описания рилсов на YouTube Shorts, Rutube и VK Видео (rl, zima27):
        // до правки команда их не разбирала, и массовый --campaign обрывался на первом таком ключе.
        config()->set('tracked_links.links', array_merge(config('tracked_links.links'), [
            'zima27-ors-p' => ['destination' => '/k/grammatika-po-kocerginoi-gr65', 'utm' => [
                'utm_source' => 'telegram_samskrte', 'utm_medium' => 'owned_channel',
                'utm_campaign' => 'sanskrit_zero_webinar_jan_2027', 'utm_content' => 'z27_p', 'utm_term' => 'beginner',
            ]],
            'zima27-yt-p' => ['destination' => '/k/grammatika-po-kocerginoi-gr65', 'utm' => [
                'utm_source' => 'youtube_shorts', 'utm_medium' => 'shorts_description',
                'utm_campaign' => 'sanskrit_zero_webinar_jan_2027', 'utm_content' => 'z27_p', 'utm_term' => 'beginner',
            ]],
            'zima27-rt-p' => ['destination' => '/k/grammatika-po-kocerginoi-gr65', 'utm' => [
                'utm_source' => 'rutube', 'utm_medium' => 'video_description',
                'utm_campaign' => 'sanskrit_zero_webinar_jan_2027', 'utm_content' => 'z27_p', 'utm_term' => 'beginner',
            ]],
            'zima27-vkv-t' => ['destination' => '/webinar-zima-2027', 'utm' => [
                'utm_source' => 'vk_video', 'utm_medium' => 'video_description',
                'utm_campaign' => 'sanskrit_zero_webinar_jan_2027', 'utm_content' => 'z27_t', 'utm_term' => 'beginner',
            ]],
        ]));

        $this->artisan('anons:ops', ['op' => 'journal-add', '--campaign' => 'zima27', '--kind' => 'обзорное'])
            ->assertExitCode(0);

        $this->assertSame(4, AnonsPlacement::query()->where('campaign', 'zima27')->count());
        foreach (['yt', 'rt', 'vkv'] as $channel) {
            $this->assertSame(1, AnonsPlacement::query()->where('channel', $channel)->count());
        }
        $row = AnonsPlacement::query()->where('link', 'zima27-vkv-t')->firstOrFail();
        $this->assertSame('t', $row->creative);
        $this->assertSame('обзорное', $row->kind);
        $this->assertSame('vk_video', $row->utm['utm_source']);
    }

    public function test_journal_add_campaign_bulk_and_story_keys_refused(): void
    {
        $this->artisan('anons:ops', ['op' => 'journal-add', '--campaign' => 'up26'])
            ->assertExitCode(0);
        $this->assertSame(2, AnonsPlacement::query()->count());

        config()->set('tracked_links.links', array_merge(config('tracked_links.links'), [
            'up26-ors-st-gita-20261005-01' => ['destination' => '/x', 'utm' => []],
        ]));
        $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'up26-ors-st-gita-20261005-01'])
            ->assertExitCode(1);
        $this->assertSame(2, AnonsPlacement::query()->count());
    }

    public function test_journal_fill_sets_tail_and_counts_click_windows(): void
    {
        $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'up26-ors-c'])
            ->assertExitCode(0);

        $published = Carbon::parse('2026-10-04 22:43:00');
        // внутри 24h — 2; ровно +24h — 1 (включительная граница); внутри 72h — 1;
        // ровно +72h — 1 (включительная граница); до публикации — не считается
        foreach ([
            '2026-10-04 23:00:00', '2026-10-05 20:00:00', '2026-10-05 22:43:00',
            '2026-10-06 18:00:00', '2026-10-07 22:43:00', '2026-10-04 20:00:00',
        ] as $at) {
            AnonsLinkClick::create(['link' => 'up26-ors-c', 'clicked_at' => Carbon::parse($at)]);
        }
        AnonsLinkClick::create(['link' => 'other-key', 'clicked_at' => $published->copy()->addHours(2)]);

        $this->artisan('anons:ops', ['op' => 'journal-fill', '--link' => 'up26-ors-c',
            '--permalink' => 'https://t.me/samskrte/633',
            '--published-at' => '2026-10-04 22:43:00',
        ])->assertExitCode(0);

        $row = AnonsPlacement::query()->where('link', 'up26-ors-c')->firstOrFail();
        $this->assertSame('https://t.me/samskrte/633', $row->permalink);
        $this->assertSame('2026-10-04 22:43:00', $row->published_at->format('Y-m-d H:i:s'));
        $this->assertSame(3, $row->clicks_24h);
        $this->assertSame(5, $row->clicks_72h);
    }

    public function test_journal_fill_requires_existing_row(): void
    {
        $this->artisan('anons:ops', ['op' => 'journal-fill', '--link' => 'nope-ors-c'])
            ->assertExitCode(1);
    }

    public function test_journal_add_records_campaign_kind(): void
    {
        // H6329: вид кампании пишется в журнал и переживает повторный
        // journal-add без --kind (не стирается идемпотентностью).
        $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'up26-ors-c', '--kind' => 'разовое'])
            ->assertExitCode(0);
        $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'up26-ors-c'])
            ->assertExitCode(0);

        $row = AnonsPlacement::query()->where('link', 'up26-ors-c')->firstOrFail();
        $this->assertSame('разовое', $row->kind);

        // journal-list показывает вид.
        $this->artisan('anons:ops', ['op' => 'journal-list'])
            ->expectsOutputToContain('[разовое]')
            ->assertExitCode(0);
    }

    public function test_journal_add_refuses_unknown_kind(): void
    {
        // Fail-closed: неизвестный вид — отказ ДО записи, а не молчаливое «пусто/всё».
        $this->artisan('anons:ops', ['op' => 'journal-add', '--link' => 'up26-ors-p', '--kind' => 'вебинар'])
            ->assertExitCode(1);
        $this->assertSame(0, AnonsPlacement::query()->count());
    }

    /** Canary на наших данных: живые ключи up26 лежат в продовом конфиге. */
    public function test_up26_keys_present_in_tracked_links_config(): void
    {
        $real = require config_path('tracked_links.php');

        $this->assertIsArray($real['links']['up26-ors-c'] ?? null);
        $this->assertIsArray($real['links']['up26-ors-p'] ?? null);
    }

    /**
     * H6531: anons:ops hdyhau — агрегат самоотчётов «откуда узнали» по
     * leads.reported_source (четвёртая нога атрибуции). Канонический ключ
     * выводится подписью, «Другое» — словами человека; null-ответы не
     * считаются; окно --days отрезает старые заявки.
     */
    public function test_hdyhau_aggregates_reported_source_counts(): void
    {
        Lead::create(['contact' => '+79990000001', 'reported_source' => 'friends']);
        Lead::create(['contact' => '+79990000002', 'reported_source' => 'friends']);
        Lead::create(['contact' => '+79990000003', 'reported_source' => 'Увидел плакат в библиотеке']);
        Lead::create(['contact' => '+79990000004']); // без ответа — не считается
        // вне окна (40 дней назад) — создан сейчас, created_at отодвинут напрямую
        $stale = Lead::create(['contact' => '+79990000005', 'reported_source' => 'tg_school']);
        $stale->forceFill(['created_at' => Carbon::now()->subDays(40)])->saveQuietly();

        $this->artisan('anons:ops', ['op' => 'hdyhau'])
            ->expectsOutputToContain('HDYHAU reported_source last 30d: 3 answer(s)')
            ->expectsOutputToContain('2  Посоветовали друзья или знакомые')
            ->expectsOutputToContain('1  Увидел плакат в библиотеке')
            ->assertSuccessful();
    }
}
