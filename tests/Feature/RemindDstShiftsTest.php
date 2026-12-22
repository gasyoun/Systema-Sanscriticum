<?php

namespace Tests\Feature;

use App\Mail\DstShiftAlertMail;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RemindDstShiftsTest extends TestCase
{
    use RefreshDatabase;

    public function test_evening_alert_starts_at_local_eight_and_is_not_repeated(): void
    {
        Mail::fake();
        Http::fake();
        Queue::fake();
        $user = User::factory()->create(['timezone' => 'Europe/Madrid', 'telegram_id' => null]);
        $group = Group::create(['name' => 'Практика']);
        $user->groups()->attach($group);
        Schedule::create([
            'title' => '0',
            'group_id' => $group->id,
            'start' => Carbon::parse('2026-04-04 11:00', 'Europe/Moscow'),
        ]);

        $this->travelTo(Carbon::parse('2026-03-28 19:59', 'Europe/Madrid'));
        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        Mail::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-03-28 20:00', 'Europe/Madrid'));
        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        Mail::assertSent(DstShiftAlertMail::class, fn ($mail) => $mail->hasTo($user->email)
            && str_contains($mail->messageText, '«0»')
            && str_contains($mail->messageText, '<b>10:00</b> вместо 09:00'));
        $this->assertDatabaseHas('tz_alerts_sent', [
            'user_id' => $user->id,
            'transition_date' => '2026-03-29',
            'stage' => 'd1_evening',
        ]);
        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        Mail::assertSent(DstShiftAlertMail::class, 1);
        Http::assertNothingSent();
    }
}
