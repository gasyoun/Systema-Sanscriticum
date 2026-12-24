<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Models\User;
use App\Services\Analytics\ActivationCompletionMetricsService;
use App\Services\StudentUnitEconomicsService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ActivationMembershipParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_integer_ids_preserve_membership_and_login_cohort_counts(): void
    {
        config(['activation_metrics.cohort_months' => 3, 'activation_metrics.min_denominator' => 1]);

        $byCount = User::factory()->create(['login_count' => 2, 'last_login_at' => null]);
        $byDate = User::factory()->create(['login_count' => 0, 'last_login_at' => '2026-01-20 12:00:00']);
        $never = User::factory()->create(['login_count' => 0, 'last_login_at' => null]);
        $staff = User::factory()->create(['role' => Roles::ACCOUNTANT, 'login_count' => 7]);
        $outside = User::factory()->create(['login_count' => 1]);
        $absentId = (int) User::query()->max('id') + 100;

        $jan = Carbon::parse('2026-01-08 12:00:00');
        $feb = Carbon::parse('2026-02-08 12:00:00');
        $anchors = collect([
            (int) $never->id => ['date' => $feb, 'course_id' => null],
            (int) $staff->id => ['date' => $jan, 'course_id' => null],
            (int) $byDate->id => ['date' => $feb, 'course_id' => null],
            $absentId => ['date' => $jan, 'course_id' => null],
            (int) $outside->id => ['date' => Carbon::parse('2025-12-31'), 'course_id' => null],
            (int) $byCount->id => ['date' => $jan, 'course_id' => null],
        ]);

        foreach ($anchors->keys() as $id) {
            $this->assertIsInt($id);
        }

        $economics = new class($anchors) extends StudentUnitEconomicsService
        {
            public function __construct(private Collection $anchors) {}

            public function acquisitionAnchors(): Collection
            {
                return $this->anchors;
            }
        };
        $actual = (new ActivationCompletionMetricsService($economics))
            ->activation(Carbon::parse('2026-03-01 12:00:00'));

        $this->assertTrue($actual['found']);
        $this->assertSame(['2026-01', '2026-02'], array_column($actual['cohorts'], 'month'));
        $this->assertSame([1, 2], array_column($actual['cohorts'], 'denominator'));
        $this->assertSame([1, 1], array_column($actual['cohorts'], 'logged_in'));
        $this->assertSame([100.0, 50.0], array_column($actual['cohorts'], 'logged_in_pct'));
        $this->assertSame(3, $actual['total']['denominator']);
        $this->assertSame(2, $actual['total']['logged_in']);
    }
}
