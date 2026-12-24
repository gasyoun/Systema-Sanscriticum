<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\CabinetProbeHealth;
use App\Models\CabinetProbeRun;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class CabinetProbeHealthPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_history_explains_missing_migration_without_querying_missing_table(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Transactional in-memory SQLite is required to remove the synthetic test table safely.');
        }
        $this->assertGreaterThan(0, DB::transactionLevel());

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        Schema::drop('cabinet_probe_runs');
        $this->assertFalse(Schema::hasTable('cabinet_probe_runs'));

        $this->get(CabinetProbeHealth::getUrl())
            ->assertOk()
            ->assertSee('Таблица cabinet_probe_runs ещё не создана')
            ->assertSee('php artisan migrate');
        $this->assertFalse(Schema::hasTable('cabinet_probe_runs'));
    }

    public function test_admin_history_renders_summary_without_fetching_full_failure_payloads(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));
        foreach ([
            ['ran_at' => '2026-10-12 08:15:00', 'healthy' => true, 'critical' => false, 'duration_ms' => 130, 'summary' => 'Синтетический успешный прогон'],
            ['ran_at' => '2026-10-12 08:30:00', 'healthy' => false, 'critical' => true, 'duration_ms' => 731, 'summary' => 'Синтетический проблемный прогон'],
        ] as $i => $attrs) {
            (new CabinetProbeRun($attrs + ['failures' => [str_repeat('synthetic-failure-', 400)]]))
                ->forceFill(['failure_count' => $i])->save();
        }

        DB::enableQueryLog();
        try {
            $response = $this->get(CabinetProbeHealth::getUrl())->assertOk();
            $queries = collect(DB::getQueryLog())->pluck('query')
                ->map(fn (string $sql) => strtolower(str_replace(['"', '`'], '', $sql)))
                ->filter(fn (string $sql) => str_contains($sql, 'from cabinet_probe_runs') && str_contains($sql, 'order by'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('select id, ran_at, healthy, critical, duration_ms, failure_count, summary from cabinet_probe_runs', $sql);
            $this->assertStringNotContainsString('failures', $sql);
        }
        $response->assertSeeInOrder(['Синтетический проблемный прогон', 'Синтетический успешный прогон'])
            ->assertSee('731')->assertSee('130')->assertDontSee('synthetic-failure-');
    }

    public function test_admin_history_honors_both_date_sort_directions_and_pagination(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->freezeTime();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]));

        $runs = [];
        for ($i = 1; $i <= 27; $i++) {
            $run = new CabinetProbeRun([
                'ran_at' => now()->subMinutes($i),
                'healthy' => true,
                'critical' => false,
                'duration_ms' => 130,
                'summary' => sprintf('Fixture probe %02d', $i),
                'failures' => [],
            ]);
            $run->forceFill(['failure_count' => 0])->save();
            $runs[] = $run;
        }
        $ids = collect($runs)->pluck('id')->all();

        $this->get(CabinetProbeHealth::getUrl())->assertOk()
            ->assertSeeInOrder(['Fixture probe 01', 'Fixture probe 02', 'Fixture probe 25'])
            ->assertDontSeeText('Fixture probe 27');

        $table = Livewire::test(CabinetProbeHealth::class)->assertOk();
        $records = $table->instance()->getTableRecords();
        $this->assertSame(25, $records->perPage());
        $this->assertTrue($records->hasMorePages());
        $this->assertSame(array_slice($ids, 0, 25), $records->getCollection()->modelKeys());

        $table->sortTable('ran_at', 'asc');
        $records = $table->instance()->getTableRecords();
        $this->assertSame(25, $records->perPage());
        $this->assertTrue($records->hasMorePages());
        $this->assertSame(array_slice(array_reverse($ids), 0, 25), $records->getCollection()->modelKeys());
        foreach ($records as $record) {
            $this->assertArrayNotHasKey('failures', $record->getAttributes());
        }

        $table->sortTable('ran_at', 'desc');
        $records = $table->instance()->getTableRecords();
        $this->assertSame(25, $records->perPage());
        $this->assertTrue($records->hasMorePages());
        $this->assertSame(array_slice($ids, 0, 25), $records->getCollection()->modelKeys());

        $table->set('tableRecordsPerPage', 50);
        $records = $table->instance()->getTableRecords();
        $this->assertSame(50, $records->perPage());
        $this->assertFalse($records->hasMorePages());
        $this->assertSame($ids, $records->getCollection()->modelKeys());
        $this->assertSame(27, CabinetProbeRun::count());

        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
