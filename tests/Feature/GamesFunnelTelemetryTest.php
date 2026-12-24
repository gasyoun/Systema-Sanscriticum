<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\GamesFunnel;
use App\Models\GameEvent;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * H1360 — анонимная воронка бесплатных тренажёров /lila:
 * приёмник /api/games/event, агрегат games:funnel, Filament-страница,
 * и приватный контракт (никаких IP/UA/PII).
 */
class GamesFunnelTelemetryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/games/event';

    /** @test */
    public function unknown_event_name_is_rejected_422(): void
    {
        $this->postJson(self::URL, [
            'anon_id' => 'abc123', 'drill' => 'ligatures', 'event' => 'hack',
        ])->assertStatus(422);

        $this->assertDatabaseCount('game_events', 0);
    }

    /** @test */
    public function valid_post_writes_exactly_one_row(): void
    {
        $this->postJson(self::URL, [
            'anon_id' => 'anon0001', 'drill' => 'ligatures', 'band' => 'top-50', 'event' => 'start',
        ])->assertNoContent();

        $this->assertDatabaseCount('game_events', 1);
        $row = GameEvent::first();
        $this->assertSame('anon0001', $row->anon_id);
        $this->assertSame('ligatures', $row->drill);
        $this->assertSame('top-50', $row->band);
        $this->assertSame('start', $row->event);
        $this->assertFalse($row->authenticated);
    }

    /** @test */
    public function the_table_stores_no_ip_or_user_agent_by_design(): void
    {
        // Приватный контракт H1360 (в силе): ни IP, ни user-agent.
        $this->assertFalse(Schema::hasColumn('game_events', 'ip_address'));
        $this->assertFalse(Schema::hasColumn('game_events', 'ip'));
        $this->assertFalse(Schema::hasColumn('game_events', 'user_agent'));
    }

    /** @test */
    public function anonymous_hit_leaves_user_id_null(): void
    {
        // H2553 §1 сузил контракт: колонка user_id теперь ЕСТЬ (метрика
        // «сыграл → сдал ДЗ»), но у анонима она обязана оставаться NULL.
        $this->postJson(self::URL, [
            'anon_id' => 'anon0003', 'drill' => 'roots', 'event' => 'start',
        ])->assertNoContent();

        $this->assertNull(GameEvent::first()->user_id);
    }

    /** @test */
    public function user_id_is_taken_from_the_session_and_never_from_the_client(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Клиент пытается подделать чужой user_id — сервер его игнорирует.
        $this->postJson(self::URL, [
            'anon_id' => 'anon0004', 'drill' => 'roots', 'event' => 'complete',
            'user_id' => 999999,
        ])->assertNoContent();

        $this->assertSame($user->id, GameEvent::first()->user_id);
    }

    /** @test */
    public function anon_id_is_stripped_to_alphanumerics(): void
    {
        // Даже если клиент пришлёт мусор/PII-подобное — очищается до [A-Za-z0-9].
        $this->postJson(self::URL, [
            'anon_id' => 'a@b.c/d e', 'drill' => 'roots', 'event' => 'start',
        ])->assertNoContent();

        $this->assertSame('abcde', GameEvent::first()->anon_id);
    }

    /** @test */
    public function authenticated_hit_is_flagged_server_side(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson(self::URL, [
            'anon_id' => 'anon0002', 'drill' => 'cloze', 'band' => 'verb-fill', 'event' => 'complete',
        ])->assertNoContent();

        $this->assertTrue(GameEvent::first()->authenticated);
    }

    /** @test */
    public function throttling_engages_after_the_per_minute_cap(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->postJson(self::URL, ['drill' => 'sort', 'event' => 'start'])->assertNoContent();
        }

        $this->postJson(self::URL, ['drill' => 'sort', 'event' => 'start'])->assertStatus(429);
    }

    /** @test */
    public function funnel_aggregation_matches_a_seeded_fixture(): void
    {
        // Показы 3, решения 2, стена 1, CTA 1 для ligatures/top-50.
        $this->seedEvents('ligatures', 'top-50', GameEvent::START, 3);
        $this->seedEvents('ligatures', 'top-50', GameEvent::COMPLETE, 2);
        $this->seedEvents('ligatures', 'top-50', GameEvent::GATE_SHOWN, 1);
        $this->seedEvents('ligatures', 'top-50', GameEvent::GATE_CTA_CLICK, 1);
        // Другой уровень — отдельная строка.
        $this->seedEvents('roots', 'top-25', GameEvent::START, 5);
        // Вне окна — не должно попасть.
        GameEvent::create([
            'anon_id' => 'old', 'drill' => 'ligatures', 'band' => 'top-50',
            'event' => GameEvent::START, 'authenticated' => false,
            'created_at' => now()->subDays(30),
        ]);

        $funnel = collect(GameEvent::funnel(now()->subDays(14)))->keyBy(
            fn ($r) => $r['drill'].'/'.$r['band']
        );

        $lig = $funnel['ligatures/top-50'];
        $this->assertSame(3, $lig['plays']);
        $this->assertSame(2, $lig['completes']);
        $this->assertSame(1, $lig['walls']);
        $this->assertSame(1, $lig['cta']);

        $this->assertSame(5, $funnel['roots/top-25']['plays']);
        $this->assertSame(0, $funnel['roots/top-25']['completes']);
    }

    /** @test */
    public function games_funnel_command_runs_and_reports_missing_surfaces(): void
    {
        $this->seedEvents('ligatures', 'top-50', GameEvent::START, 2);

        $this->artisan('games:funnel --days=14')
            ->assertExitCode(0)
            ->expectsOutputToContain('ligatures')
            // Семейства без данных перечисляются честно, не молча нулём.
            ->expectsOutputToContain('cloze');
    }

    /** @test */
    public function games_funnel_command_reports_cta_to_register_conversion(): void
    {
        GameEvent::create([
            'anon_id' => 'clicker1', 'drill' => 'sort', 'event' => GameEvent::GATE_CTA_CLICK,
            'authenticated' => false, 'created_at' => now()->subHours(2),
        ]);
        GameEvent::create([
            'anon_id' => 'clicker1', 'drill' => 'sort', 'event' => GameEvent::START,
            'authenticated' => true, 'created_at' => now()->subHour(),
        ]);

        $this->artisan('games:funnel --days=14')
            ->assertExitCode(0)
            ->expectsOutputToContain('CTA -> регистрация: 1/1');
    }

    /** @test */
    public function cta_registration_rate_merges_via_authenticated_flag_not_a_user_id_column(): void
    {
        // H1678 D6/D10: KPI is computed from the SAME anon_id later carrying
        // authenticated=true — game_events never stores a user_id (R20/152-ФЗ).
        GameEvent::create([
            'anon_id' => 'guestA', 'drill' => 'match', 'event' => GameEvent::GATE_CTA_CLICK,
            'authenticated' => false, 'created_at' => now()->subDays(2),
        ]);
        GameEvent::create([
            'anon_id' => 'guestA', 'drill' => 'match', 'event' => GameEvent::START,
            'authenticated' => true, 'created_at' => now()->subDay(),
        ]);
        // A second clicker who never comes back authenticated.
        GameEvent::create([
            'anon_id' => 'guestB', 'drill' => 'match', 'event' => GameEvent::GATE_CTA_CLICK,
            'authenticated' => false, 'created_at' => now()->subDays(2),
        ]);

        $rate = GameEvent::ctaRegistrationRate(now()->subDays(14));

        $this->assertSame(2, $rate['clickers']);
        $this->assertSame(1, $rate['registered']);
        $this->assertSame(50.0, $rate['rate']);
        $this->assertTrue($rate['baseline_only']); // sample < 50
    }

    /** @test */
    public function cta_registration_rate_ignores_a_merge_outside_the_seven_day_window(): void
    {
        GameEvent::create([
            'anon_id' => 'guestLate', 'drill' => 'roots', 'event' => GameEvent::GATE_CTA_CLICK,
            'authenticated' => false, 'created_at' => now()->subDays(10),
        ]);
        GameEvent::create([
            'anon_id' => 'guestLate', 'drill' => 'roots', 'event' => GameEvent::START,
            'authenticated' => true, 'created_at' => now()->subDays(2), // 8 days after the click
        ]);

        $rate = GameEvent::ctaRegistrationRate(now()->subDays(14));

        $this->assertSame(1, $rate['clickers']);
        $this->assertSame(0, $rate['registered']);
        $this->assertSame(0.0, $rate['rate']);
    }

    /** @test */
    public function cta_registration_rate_batches_queries_without_changing_the_window(): void
    {
        $firstClick = now()->subDays(9)->startOfSecond();
        for ($i = 0; $i < 205; $i++) {
            $anon = 'fixture-batch-'.$i;
            GameEvent::create([
                'anon_id' => $anon, 'drill' => 'match', 'event' => GameEvent::GATE_CTA_CLICK,
                'authenticated' => false, 'created_at' => $firstClick,
            ]);
            GameEvent::create([
                'anon_id' => $anon, 'drill' => 'match', 'event' => GameEvent::START,
                'authenticated' => true,
                'created_at' => $i % 2 === 0 ? $firstClick->copy()->addDays(7) : $firstClick->copy()->addDays(7)->addSecond(),
            ]);
        }

        DB::enableQueryLog();
        $rate = GameEvent::ctaRegistrationRate(now()->subDays(14));
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_starts_with(strtolower($query['query']), 'select'));
        DB::disableQueryLog();
        $this->assertSame(['clickers' => 205, 'registered' => 103, 'rate' => 50.2, 'baseline_only' => false], $rate);
        $this->assertCount(4, $queries);

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        $this->get('/admin/games-funnel')->assertOk()->assertSee('50.2');
    }

    /** @test */
    public function funnel_page_is_visible_to_manager_and_admin_but_not_teacher(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));
        $this->assertTrue(GamesFunnel::canAccess());

        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        $this->assertTrue(GamesFunnel::canAccess());

        $this->actingAs(User::factory()->create(['role' => Roles::TEACHER]));
        $this->assertFalse(GamesFunnel::canAccess());
    }

    /** @test */
    public function funnel_page_renders_for_admin(): void
    {
        $this->seedEvents('ligatures', 'top-50', GameEvent::START, 4);
        $this->seedEvents('ligatures', 'top-50', GameEvent::COMPLETE, 1);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        Livewire::test(GamesFunnel::class)
            ->assertOk()
            ->assertSee('ligatures');
    }

    /** @test */
    public function gate_js_gating_state_is_untouched_by_telemetry(): void
    {
        // Контракт H1360/H1678: gate.js и telemetry.js остаются независимы —
        // gate.js не вызывает телеметрию напрямую, telemetry.js не читает/не
        // пишет gate-состояние (per-family счётчик из H1678).
        $base = base_path('public/lila');
        $gate = file_get_contents($base.'/gate.js');
        $telemetry = file_get_contents($base.'/telemetry.js');

        // gate.js хранит свой ключ (5 игр на семейство, H1678) и не вызывает телеметрию.
        $this->assertStringContainsString('sgx_plays_v2', $gate);
        $this->assertStringContainsString('showWall', $gate);
        $this->assertStringNotContainsString('telemetry', $gate);
        $this->assertStringNotContainsString('/api/games/event', $gate);

        // telemetry.js использует ДРУГОЙ ключ и не читает/не пишет gate-состояние.
        $this->assertStringContainsString('sgx_anon_v1', $telemetry);
        $this->assertStringNotContainsString('sgx_plays_v2', $telemetry);
    }

    private function seedEvents(string $drill, ?string $band, string $event, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            GameEvent::create([
                'anon_id' => "seed{$i}",
                'drill' => $drill,
                'band' => $band,
                'event' => $event,
                'authenticated' => false,
                'created_at' => now()->subHours(1),
            ]);
        }
    }
}
