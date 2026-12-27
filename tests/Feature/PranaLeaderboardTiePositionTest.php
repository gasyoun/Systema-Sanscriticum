<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\TrackUserActivity;
use App\Models\PranaTransaction;
use App\Models\User;
use App\Support\PranaLeaderboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PranaLeaderboardTiePositionTest extends TestCase
{
    use RefreshDatabase;

    public function test_my_position_is_the_same_in_the_top_list_and_in_the_appended_row(): void
    {
        $this->travelTo(Carbon::parse('2026-10-14 12:00'));
        Http::preventStrayRequests();
        Queue::fake();
        $this->withoutMiddleware(TrackUserActivity::class);
        config(['leaderboards.boards' => ['prana' => config('leaderboards.boards.prana')]]);

        $this->scorer(1000, now(), admin: true);
        $this->scorer(5, now());
        $this->scorer(80, now());
        $this->scorer(80, now());
        $me = $this->scorer(80, now());
        $this->scorer(80, now()); // Later ID: does not outrank me on a tie.
        $this->scorer(100, now()->subMonth()); // Leads only on the all-time board.
        $this->actingAs($me);

        // A wide board supplies the canonical score-descending, ID-ascending order.
        $wide = $this->dashboardPositions(6);
        $this->assertSame(['week' => 3, 'month' => 3, 'all' => 4], $wide);

        // With only one leader visible, my appended row must show the same place.
        $this->assertSame($wide, $this->dashboardPositions(1));
        foreach ($wide as $period => $position) {
            $this->assertSame($position, PranaLeaderboard::positionFor($me->id, $period));
        }
    }

    private function scorer(int $score, Carbon $at, bool $admin = false): User
    {
        $user = User::factory()->create(['lifetime_prana' => $score, 'is_admin' => $admin]);
        PranaTransaction::forceCreate([
            'user_id' => $user->id, 'amount' => $score, 'reason' => 'lesson_complete', 'created_at' => $at,
        ]);

        return $user;
    }

    /** @return array<string, int> */
    private function dashboardPositions(int $limit): array
    {
        config(['leaderboards.limit' => $limit]);
        $response = $this->get(route('student.dashboard'))->assertOk();
        $board = collect($response->viewData('gamificationBoards'))->firstWhere('key', 'prana');
        $medals = (new Crawler($response->getContent()))
            ->filterXPath('//li[.//span[normalize-space(.)="вы"]]/span[1]')
            ->each(fn (Crawler $span): string => $span->text());
        $positions = [];
        foreach (PranaLeaderboard::periods() as $period) {
            $rows = $board['periods'][$period];
            $me = $rows->where('is_me', true);
            $this->assertCount(1, $me);
            $positions[$period] = $me->first()['position'];
        }
        $this->assertSame(array_map(fn (int $rank): string => match ($rank) {
            1 => '🥇', 2 => '🥈', 3 => '🥉', default => (string) $rank,
        }, array_values($positions)), $medals);

        return $positions;
    }
}
