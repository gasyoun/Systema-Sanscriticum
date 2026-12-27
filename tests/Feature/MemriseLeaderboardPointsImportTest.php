<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MemriseLeaderboardImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MemriseLeaderboardPointsImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_short_row_missing_its_score_does_not_abort_the_following_rows(): void
    {
        $disk = Storage::fake('local');
        $disk->put('scores.csv', "course_id,username,points,period,rank\n6679375,MissingScore\n6679375,Complete,42,week,1\n");

        $this->artisan('leaderboard:import-memrise', ['path' => $disk->path('scores.csv')])
            ->expectsOutputToContain('1 row(s); skipped 1')
            ->assertSuccessful();

        $this->assertDatabaseCount('memrise_leaderboard_imports', 1);
        $this->assertDatabaseHas('memrise_leaderboard_imports', ['username' => 'Complete', 'points' => 42, 'period' => 'week', 'rank' => 1]);
    }

    public function test_incomplete_or_invalid_scores_do_not_replace_the_last_import(): void
    {
        $disk = Storage::fake('local');
        $path = $disk->path('scores.csv');
        $header = "course_id,username,points\n";
        $disk->put('scores.csv', $header."6679375,ReturningLearner,6200\n6679375,ZeroIsValid,32\n");
        $this->artisan('leaderboard:import-memrise', ['path' => $path])->assertSuccessful();

        $disk->put('scores.csv', $header.implode("\n", [
            '6679375,ReturningLearner,N/A',
            '6679375,ReturningLearner,12.5',
            '6679375,ReturningLearner,-15',
            '6679375,OutOfRange,4294967296',
            '6679375,ReturningLearner,',
            '6679375,NoScoreYet,',
            '6679375,ZeroIsValid,0',
            '6679375,Grouped,"1,250"',
            '6679375,Padded,00080',
            '6679375,UpperBound,"4,294,967,295"',
            "6679375,NarrowSpace,1\u{202f}999",
            '6679375,BadGrouping,"12,5"',
        ]));
        $this->assertSame(0, Artisan::call('leaderboard:import-memrise', ['path' => $path, '--dry-run' => true]));
        $dryReport = Artisan::output();
        $this->assertDatabaseCount('memrise_leaderboard_imports', 2);
        $this->assertDatabaseHas('memrise_leaderboard_imports', ['username' => 'ZeroIsValid', 'points' => 32]);

        $this->assertSame(0, Artisan::call('leaderboard:import-memrise', ['path' => $path]));

        $this->assertSame(
            ['Grouped' => 1250, 'NarrowSpace' => 1999, 'Padded' => 80, 'ReturningLearner' => 6200, 'UpperBound' => 4294967295, 'ZeroIsValid' => 0],
            MemriseLeaderboardImport::query()->orderBy('username')->pluck('points', 'username')->all(),
        );
        $this->assertStringContainsString('5 row(s); skipped 7', $dryReport);
        $this->assertStringContainsString('5 row(s); skipped 7', Artisan::output());
    }
}
