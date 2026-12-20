<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\GoalCheckins;
use App\Models\Goal;
use App\Models\GoalCheckin;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoalCheckinSnapshotQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_goal_page_reads_latest_checkins_without_a_separate_query_per_goal(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2030-06-15 12:00:00', 'Europe/Moscow'));
        $owner = User::factory()->create(['name' => 'Учебный владелец', 'role' => Roles::SUPER_ADMIN]);
        $goal = static fn (string $title, string $status = Goal::STATUS_ACTIVE): Goal => Goal::query()->create([
            'user_id' => $owner->id,
            'title' => $title,
            'target_metric' => 'шагов',
            'starting_value' => 11.25,
            'target_value' => 100,
            'period_start' => '2030-06-01',
            'period_end' => '2030-06-30',
            'status' => $status,
        ]);
        $checkin = static fn (Goal $g, float $value, int $daysAgo): GoalCheckin => GoalCheckin::query()->create([
            'goal_id' => $g->id,
            'value_at_checkin' => $value,
            'level' => 'success',
            'checked_in_at' => now()->subDays($daysAgo),
        ]);

        $withHistory = $goal('Учебная цель с историей');
        $checkin($withHistory, 37.25, 1);
        $checkin($withHistory, 72.5, 2);
        $goal('Учебная цель без истории');
        $checkin($goal('Учебная цель с нулём'), 0.0, 1);
        for ($i = 4; $i <= 8; $i++) {
            $checkin($goal('Учебная цель '.$i), 40 + $i, 1);
        }
        $checkin($goal('Завершённый контроль', Goal::STATUS_DONE), 99, 1);

        $this->actingAs($owner);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(GoalCheckins::getUrl())->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $response->assertSeeText('37.25 / 100 шагов')
            ->assertDontSeeText('72.5 / 100 шагов')
            ->assertSeeText('11.25 / 100 шагов')
            ->assertSeeText('0 / 100 шагов')
            ->assertSeeText('48 / 100 шагов')
            ->assertDontSeeText('Завершённый контроль');
        $separateCheckinQueries = array_filter($queries, static function (array $query): bool {
            $sql = str_replace(['"', chr(96)], '', $query['query']);

            return preg_match('/^select [^()]* from goal_checkins\b/i', $sql) === 1;
        });
        $this->assertCount(0, $separateCheckinQueries);
        $this->assertDatabaseCount('goal_checkins', 9);
    }
}
