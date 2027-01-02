<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\FinanceCockpit;
use App\Models\Course;
use App\Models\PaymentPromise;
use App\Models\User;
use App\Support\FinanceCockpitReport;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class FinanceCockpitPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Renders the page, which compiles finance-cockpit.blade.php — this would have
     * caught the `use`-inside-@php ParseError that 500'd the page on prod. Also
     * exercises the report methods against an empty DB (must not error on zero data).
     */
    public function test_finance_cockpit_renders_for_admin(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        Livewire::actingAs($admin)
            ->test(FinanceCockpit::class)
            ->assertSuccessful();
    }

    public function test_calendar_keeps_overdue_promise_after_it_expires(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 10:00:00'));
        try {
            $promise = PaymentPromise::create([
                'user_id' => User::factory()->create()->id,
                'course_id' => Course::factory()->create()->id,
                'promised_at' => '2026-01-01',
                'amount' => 10000,
                'status' => PaymentPromise::STATUS_ACTIVE,
            ]);
            $report = app(FinanceCockpitReport::class);

            $before = $report->calendar();
            $this->assertSame(10000.0, $before['overdue']);
            $this->assertSame(1, $before['overdueCount']);
            $this->assertSame(10000.0, $before['gap']);

            $promise->update(['status' => PaymentPromise::STATUS_EXPIRED]);

            $after = $report->calendar();
            $this->assertSame(10000.0, $after['overdue']);
            $this->assertSame(1, $after['overdueCount']);
            $this->assertSame($before['gap'], $after['gap']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
