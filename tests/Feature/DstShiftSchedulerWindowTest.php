<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\DstShiftAlertMail;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule as CommandSchedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DstShiftSchedulerWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.dst_shift_alerts' => true]);
    }

    /** Exercise only this registered event, not the rest of the scheduler. */
    private function tick(Carbon $when): bool
    {
        $this->travelTo($when->copy()->timezone('Europe/Moscow'));
        $event = collect(app(CommandSchedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'tz:remind-dst-shifts'));
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        if (! $event->isDue($this->app) || ! $event->filtersPass($this->app)) {
            return false;
        }

        $args = str_contains($event->command, '--scheduled') ? ['--scheduled' => true] : [];
        $this->artisan('tz:remind-dst-shifts', $args)->assertSuccessful();

        return true;
    }

    private function student(string $zone, Carbon $sessionStart, bool $travel = false): User
    {
        $user = User::factory()->create(['timezone' => $travel ? 'Europe/Moscow' : $zone, 'telegram_id' => null]);
        if ($travel) {
            $user->forceFill(['tz_override' => $zone, 'tz_override_until' => $sessionStart->toDateString()])->save();
        }
        $group = Group::factory()->create();
        $user->groups()->attach($group);
        Schedule::create(['title' => 'Practice', 'group_id' => $group->id, 'start' => $sessionStart]);

        return $user;
    }

    public static function eveningTicks(): array
    {
        return [
            'Madrid home zone' => ['Europe/Madrid', '2026-03-28 20:00', false],
            'New York across UTC midnight' => ['America/New_York', '2026-03-07 20:00', true],
            'Newfoundland half-hour zone' => ['America/St_Johns', '2026-03-07 20:30', false],
            'Chatham quarter-hour zone' => ['Pacific/Chatham', '2026-09-26 20:45', false],
        ];
    }

    #[DataProvider('eveningTicks')]
    public function test_a_scheduled_tick_delivers_each_local_evening_notice_once(string $zone, string $time, bool $travel): void
    {
        $evening = Carbon::parse($time, $zone);
        $session = $evening->copy()->addDays(2)->setTime(12, 0)->timezone('Europe/Moscow');
        $student = $this->student($zone, $session, $travel);
        $unrelated = $this->student('Asia/Kolkata', $session);
        $away = $this->student($zone, $session);
        $away->forceFill(['tz_override' => 'Asia/Kolkata', 'tz_override_until' => $session->toDateString()])->save();
        $this->assertTrue($this->tick($evening->copy()->subHour()));
        Mail::assertNothingSent();

        $loaded = [];
        User::retrieved(function (User $user) use (&$loaded): void {
            $loaded[] = $user->id;
        });

        $this->assertTrue($this->tick($evening));
        $this->assertTrue($this->tick($evening));
        $this->assertNotContains($unrelated->id, $loaded);
        $this->assertTrue($this->tick($evening->copy()->addHour()));
        Mail::assertSent(DstShiftAlertMail::class, 1);
        $this->assertTrue(Mail::sent(DstShiftAlertMail::class)->sole()->hasTo($student->email));
        $this->assertDatabaseHas('tz_alerts_sent', ['user_id' => $student->id, 'stage' => 'd1_evening']);
        $this->assertDatabaseCount('tz_alerts_sent', 1);
    }

    public function test_weekly_full_scan_stays_at_ten_moscow_and_ordinary_ticks_do_not_read_users(): void
    {
        $this->student('Europe/Madrid', Carbon::parse('2026-03-30 12:00', 'Europe/Moscow'));
        $userReads = [];
        DB::listen(function (QueryExecuted $query) use (&$userReads): void {
            if (str_contains($query->sql, 'from "users"')) {
                $userReads[] = $query->sql;
            }
        });

        $this->assertTrue($this->tick(Carbon::parse('2026-03-22 09:00', 'Europe/Moscow')));
        $this->assertSame([], $userReads);
        Mail::assertNothingSent();

        $this->assertTrue($this->tick(Carbon::parse('2026-03-22 10:00', 'Europe/Moscow')));
        Mail::assertSent(DstShiftAlertMail::class, 1);
        $this->assertDatabaseHas('tz_alerts_sent', ['stage' => 'd7']);
    }

    public function test_disabled_feature_skips_the_scheduled_event(): void
    {
        config(['features.dst_shift_alerts' => false]);
        $this->assertFalse($this->tick(Carbon::parse('2026-03-22 10:00', 'Europe/Moscow')));
        Mail::assertNothingSent();
        $this->assertDatabaseCount('tz_alerts_sent', 0);
    }
}
