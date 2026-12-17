<?php

declare(strict_types=1);

namespace Tests\Feature\Activity;

use App\Http\Middleware\TrackUserActivity;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Prana\PranaService;
use App\Services\StreakService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrackUserActivityTest extends TestCase
{
    use RefreshDatabase;

    private function requestWithSession(string $id): Request
    {
        $request = Request::create('/dashboard', 'GET');
        $request->setLaravelSession(new Store('test_session', new ArraySessionHandler(120), $id));

        return $request;
    }

    private function middlewareFor(User $user, int $calls = 1): TrackUserActivity
    {
        $this->actingAs($user);
        Redis::shouldReceive('set')
            ->times($calls)
            ->with('activity:throttled:'.$user->id, '1', 'EX', 60, 'NX')
            ->andReturnTrue();
        $this->mock(PranaService::class)->shouldReceive('awardDailyLogin')->times($calls)->andReturnFalse();
        $this->mock(StreakService::class)->shouldReceive('touch')->times($calls)->andReturn(1);

        return app(TrackUserActivity::class);
    }

    public function test_active_session_heartbeat_increments_with_two_total_writes(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['is_admin' => false]);
        $session = UserSession::create([
            'user_id' => $user->id,
            'session_id' => Str::random(40),
            'started_at' => now()->subMinutes(10),
            'last_heartbeat_at' => now()->subMinutes(5),
            'pages_viewed' => 3,
            'is_active' => true,
        ]);
        $request = $this->requestWithSession($session->session_id);
        $middleware = $this->middlewareFor($user, 2);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            for ($i = 0; $i < 2; $i++) {
                $response = $middleware->handle($request, fn () => response('ok'));
                $this->assertSame('ok', $response->getContent());
            }
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(4, $queries);
        $this->assertSame(5, $session->refresh()->pages_viewed);
        $this->assertEquals(now(), $session->last_heartbeat_at);
        $this->assertEquals(now(), $user->refresh()->last_activity_at);
    }

    public function test_closed_session_is_reactivated_by_the_fallback(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $session = UserSession::create([
            'user_id' => $user->id,
            'session_id' => Str::random(40),
            'started_at' => now()->subHour(),
            'last_heartbeat_at' => now()->subMinutes(30),
            'ended_at' => now()->subMinutes(30),
            'pages_viewed' => 7,
            'is_active' => false,
        ]);

        $this->middlewareFor($user)->handle($this->requestWithSession($session->session_id), fn () => response('ok'));

        $session->refresh();
        $this->assertTrue($session->is_active);
        $this->assertSame(0, $session->pages_viewed);
        $this->assertNull($session->ended_at);
        $this->assertSame(1, UserSession::where('session_id', $session->session_id)->count());
    }

    public function test_missing_session_is_created_by_the_fallback(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $id = Str::random(40);

        $this->middlewareFor($user)->handle($this->requestWithSession($id), fn () => response('ok'));

        $this->assertDatabaseHas('user_sessions', ['session_id' => $id, 'user_id' => $user->id, 'is_active' => true]);
    }
}
