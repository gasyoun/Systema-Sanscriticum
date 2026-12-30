<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Jobs\SendMessengerAlerts;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Schedule;
use App\Models\User;
use App\Models\WebinarAttendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AbsenceNotificationDueWindowTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private User $present;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Mail::fake();
        Notification::fake();
        Http::preventStrayRequests();
        MarketingSetting::create(['absent_notify_enabled' => true, 'absent_notify_delay_minutes' => 1440]);
        MarketingSetting::flushCached();
        $this->group = Group::create(['name' => 'Practice']);
        $this->group->users()->attach(User::factory()->create(['telegram_id' => 123, 'email' => 'student@example.test']));
        $this->present = User::factory()->create(['telegram_id' => 124, 'email' => 'present@example.test']);
        $this->group->users()->attach($this->present);
    }

    private function lesson(Carbon $start, ?Carbon $end): Schedule
    {
        $lesson = Schedule::create(['title' => 'Practice', 'group_id' => $this->group->id, 'start' => $start, 'end' => $end]);
        WebinarAttendance::create([
            'schedule_id' => $lesson->id,
            'user_id' => $this->present->id,
            'zoom_participant_uuid' => 'present-'.$lesson->id,
            'joined_at' => $start,
            'duration_seconds' => 3600,
        ]);

        return $lesson;
    }

    public static function durations(): array
    {
        return [
            'explicit end' => [true, 1],
            'standard duration' => [false, Schedule::DEFAULT_DURATION_HOURS],
            'long lesson' => [true, 27],
        ];
    }

    #[DataProvider('durations')]
    public function test_a_full_day_delay_is_counted_from_the_end_and_sends_only_once(bool $explicit, int $hours): void
    {
        $end = Carbon::parse('2026-05-06 10:03', 'Europe/Moscow');
        $due = $end->copy()->addDay();
        $lesson = $this->lesson($end->copy()->subHours($hours), $explicit ? $end : null);

        $this->travelTo($due->copy()->subMinute());
        $this->artisan('classes:notify-absent')->assertSuccessful();
        Bus::assertNotDispatched(SendMessengerAlerts::class);
        $this->assertNull($lesson->fresh()->absent_notified_at);

        // The first five-minute scheduler tick after the exact due time.
        $this->travelTo($due->copy()->addMinutes(2));
        $this->artisan('classes:notify-absent')->assertSuccessful();
        $this->artisan('classes:notify-absent')->assertSuccessful();
        Bus::assertDispatchedTimes(SendMessengerAlerts::class, 1);
        $this->assertNotNull($lesson->fresh()->absent_notified_at);
    }

    public function test_a_missed_tick_does_not_backfill_stale_lessons_older_than_a_day(): void
    {
        $now = Carbon::parse('2026-05-07 10:15', 'Europe/Moscow');
        $this->travelTo($now);
        $expiredEnd = $now->copy()->subDay()->subMinutes(6);
        $this->lesson($expiredEnd->copy()->subHour(), $expiredEnd);
        $this->lesson($expiredEnd->copy()->subHours(Schedule::DEFAULT_DURATION_HOURS), null);
        // An explicit shorter lesson must not be reselected by its default-duration deadline.
        $shortStart = $now->copy()->subDay()->subHours(Schedule::DEFAULT_DURATION_HOURS)->subMinute();
        $this->lesson($shortStart, $shortStart->copy()->addMinutes(15));

        $this->artisan('classes:notify-absent')->assertSuccessful();
        Bus::assertNotDispatched(SendMessengerAlerts::class);
        $this->assertSame(0, Schedule::whereNotNull('absent_notified_at')->count());
    }

    public function test_a_backwards_legacy_end_does_not_send_while_the_lesson_is_still_on(): void
    {
        $start = Carbon::parse('2026-05-06 10:00', 'Europe/Moscow');
        $lesson = $this->lesson($start, $start->copy()->subHour());
        $this->travelTo($start->copy()->addMinutes(20));
        $this->artisan('classes:notify-absent', ['--minutes' => 0])->assertSuccessful();
        Bus::assertNotDispatched(SendMessengerAlerts::class);
        $this->assertNull($lesson->fresh()->absent_notified_at);

        $this->travelTo($start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS));
        $this->artisan('classes:notify-absent', ['--minutes' => 0])->assertSuccessful();
        Bus::assertDispatchedTimes(SendMessengerAlerts::class, 1);
    }
}
