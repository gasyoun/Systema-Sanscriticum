<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Models\MemriseLeaderboardImport;
use App\Models\User;
use App\Services\Leaderboard\LeaderboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class MemriseLeaderboardPeriodsTest extends TestCase
{
    use RefreshDatabase;

    private function import(string $courseId, string $username, array $periods, ?User $user = null): void
    {
        foreach ($periods as $period => $points) {
            MemriseLeaderboardImport::create([
                'course_id' => $courseId,
                'username' => $username,
                'points' => $points,
                'period' => $period,
                'user_id' => $user?->id,
                'imported_at' => now(),
            ]);
        }
    }

    public function test_overlapping_imported_slices_are_separate_cabinet_rankings(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => false, 'prana.enabled' => true]);

        $user = User::factory()->create(['is_admin' => false, 'lifetime_prana' => 0]);
        $this->import('6679375', 'FixtureLinked', ['all' => 1000, 'week' => 120, 'month' => 30], $user);
        $this->import('6679375', 'FixtureUnlinked', ['all' => 900, 'week' => 150, 'month' => 25]);

        $service = app(LeaderboardService::class);
        $expected = ['all' => 1000, 'week' => 120, 'month' => 30];
        $rankings = ['all' => [1000, 900], 'week' => [150, 120], 'month' => [30, 25]];
        $html = $this->actingAs($user)->get(route('student.dashboard'))->assertOk()->getContent();
        $page = new Crawler($html);
        foreach (['memrise_import_6679375', 'memrise_import_all'] as $boardKey) {
            $board = $page->filterXPath('//div[@x-show="board === \''.$boardKey.'\'"]');
            $this->assertCount(1, $board);

            foreach ($expected as $period => $score) {
                $rows = $service->rows($boardKey, $period, 10, $user->id);
                $this->assertSame($rankings[$period], $rows->pluck('score')->all());
                $this->assertSame($score, $rows->firstWhere('is_me', true)['score']);
                $this->assertSame('FixtureUnlinked', $rows->firstWhere('is_me', false)['display']);
                $panel = $board->filterXPath('.//div[@x-show="period === \''.$period.'\'"]');
                $me = $panel->filterXPath('.//li[contains(@class,"border-amber-200")]');
                $this->assertCount(1, $me);
                $this->assertSame(number_format($score, 0, '.', ' '), $me->filter('span.tabular-nums')->last()->text());
            }
        }

        $combined = $service->rows('combined', 'all', 10, $user->id);
        $this->assertSame([1000], $combined->pluck('score')->all());
        $this->assertTrue($service->rows('combined', 'week', 10)->isEmpty());
        $this->assertTrue($service->rows('combined', 'month', 10)->isEmpty());
        $combinedPanel = $page->filterXPath('//div[@x-show="board === \'combined\'"]//div[@x-show="period === \'all\'"]');
        $this->assertSame('1 000', $combinedPanel->filter('li span.tabular-nums')->last()->text());
        Http::assertNothingSent();
    }

    public function test_fallback_is_scoped_to_boards_that_have_only_all_time_data(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'lifetime_prana' => 0]);
        $this->import('6679375', 'FixtureLearner', ['all' => 400], $user);
        $this->import('6502608', 'FixtureLearner', ['all' => 200, 'month' => 60], $user);
        $this->import('6508023', 'FixtureLearner', ['week' => 70], $user);

        $service = app(LeaderboardService::class);
        foreach ([
            'memrise_import_6679375' => ['all' => [400], 'week' => [400], 'month' => [400]],
            'memrise_import_6502608' => ['all' => [200], 'week' => [], 'month' => [60]],
            'memrise_import_6508023' => ['all' => [], 'week' => [70], 'month' => []],
            'memrise_import_6517849' => ['all' => [], 'week' => [], 'month' => []],
            'memrise_import_all' => ['all' => [600], 'week' => [70], 'month' => [60]],
            'combined' => ['all' => [600], 'week' => [], 'month' => []],
        ] as $board => $periods) {
            foreach ($periods as $period => $scores) {
                $this->assertSame($scores, $service->rows($board, $period)->pluck('score')->all(), $board.' '.$period);
            }
        }
    }

    public function test_period_selection_uses_a_bounded_number_of_import_queries(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $user = User::factory()->create(['is_admin' => false]);
            $this->import('6679375', 'FixtureLearner'.$i, ['all' => 1000 - $i, 'week' => 120 - $i], $user);
        }

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $rows = app(LeaderboardService::class)->rows('memrise_import_6679375', 'week', 20);
            $queries = collect(DB::getQueryLog())->filter(fn ($entry) => preg_match('/\bfrom\s+["`]?memrise_leaderboard_imports\b/i', $entry['query']) === 1);
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(12, $rows);
        $this->assertCount(2, $queries); // Scope existence and data, independent of user count.
    }
}
