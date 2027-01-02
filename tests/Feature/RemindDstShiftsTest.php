<?php

namespace Tests\Feature;

use App\Mail\DstShiftAlertMail;
use App\Models\Course;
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

    public function test_weekly_alert_uses_the_first_rostered_lesson_from_the_transition_instant(): void
    {
        config(['features.dst_shift_alerts' => true]);
        Mail::fake();
        Http::fake();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-22 10:00', 'Europe/Moscow'));
        $user = User::factory()->create(['timezone' => 'Europe/Madrid', 'telegram_id' => null]);
        $group = Group::create(['name' => 'Практика']);
        $former = Group::create(['name' => 'Архив']);
        $user->groups()->attach($group);
        $user->groups()->attach($former, ['left_at' => now()->subDay()]);
        $course = Course::factory()->create();
        $course->groups()->attach($group);
        $transition = Carbon::parse('2026-03-29 04:00', 'Europe/Moscow');
        Schedule::create(['title' => 'До перехода', 'start' => $transition->copy()->subMinute(), 'group_id' => $group->id]);
        Schedule::create(['title' => 'Вне групп', 'start' => $transition]);
        Schedule::create(['title' => 'Другой курс', 'start' => $transition->copy()->addHour(), 'course_id' => Course::factory()->create()->id]);
        Schedule::create(['title' => 'Бывшая группа', 'start' => $transition->copy()->addHours(2), 'course_id' => $course->id, 'group_id' => $former->id]);

        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        Mail::assertNothingSent();
        Schedule::create(['title' => 'Чтение & перевод <А>', 'start' => $transition->copy()->addHours(3), 'course_id' => $course->id]);
        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        $mail = Mail::sent(DstShiftAlertMail::class)->sole();
        $mail->assertTo($user->email);
        $mail->assertSeeInText('«Чтение & перевод <А>»');
        $mail->assertSeeInText('06:00 вместо 05:00');
        $mail->assertSeeInText('Общество ревнителей санскрита');
        Mail::assertSent(DstShiftAlertMail::class, 1);
        Http::assertNothingSent();
    }

    public function test_failed_telegram_falls_back_to_email_and_then_marks_sent(): void
    {
        config(['features.dst_shift_alerts' => true]);
        Mail::fake();
        Http::fake(['api.telegram.org/*' => Http::response('telegram unavailable', 500)]);
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-22 10:00', 'Europe/Moscow'));
        $user = User::factory()->create(['timezone' => 'Europe/Madrid', 'telegram_id' => '123456']);
        $group = Group::create(['name' => 'Практика']);
        $user->groups()->attach($group);
        $course = Course::factory()->create();
        $course->groups()->attach($group);
        Schedule::create([
            'title' => 'Чтение',
            'start' => Carbon::parse('2026-03-29 04:00', 'Europe/Moscow')->addHours(3),
            'course_id' => $course->id,
        ]);

        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();

        $mail = Mail::sent(DstShiftAlertMail::class)->sole();
        $mail->assertTo($user->email);
        $mail->assertSeeInText('«Чтение»');
        $this->assertDatabaseHas('tz_alerts_sent', [
            'user_id' => $user->id,
            'transition_date' => '2026-03-29',
            'stage' => 'd7',
        ]);
        Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), 'api.telegram.org/'));
    }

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
        $this->assertFalse(config('features.dst_shift_alerts'));
        config(['features.dst_shift_alerts' => true]);
        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        Mail::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-03-28 20:00', 'Europe/Madrid'));
        config(['features.dst_shift_alerts' => false]);
        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        Mail::assertNothingSent();
        Http::assertNothingSent();
        $this->assertDatabaseCount('tz_alerts_sent', 0);

        config(['features.dst_shift_alerts' => true]);
        $this->artisan('tz:remind-dst-shifts')->assertSuccessful();
        $mail = Mail::sent(DstShiftAlertMail::class)->sole();
        $mail->assertTo($user->email);
        $mail->assertSeeInText('«0»');
        $mail->assertSeeInText('10:00 вместо 09:00');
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
