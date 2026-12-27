<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CourseWaitlistItem;
use App\Models\StudentAvailabilityWindow;
use App\Models\User;
use App\Support\StudentAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StudentAvailabilityUpcomingSlotTest extends TestCase
{
    use RefreshDatabase;

    private function allowMonday(User $user, string $date): void
    {
        StudentAvailabilityWindow::create([
            'user_id' => $user->id, 'source' => 'student', 'kind' => 'allow',
            'rrule' => 'FREQ=WEEKLY;BYDAY=MO', 'start_time' => '17:00', 'end_time' => '19:00',
            'tzid' => 'Europe/Moscow', 'valid_from' => $date, 'valid_until' => $date,
        ]);
    }

    public function test_dashboard_includes_a_slot_still_to_come_today_but_not_its_expired_repeat(): void
    {
        Http::preventStrayRequests();
        config(['features.availability_windows' => true, 'features.waitlist_voting' => true, 'features.cabinet_hybrid' => false]);
        $user = User::factory()->create(['timezone' => 'Europe/Moscow']);
        $this->allowMonday($user, '2030-06-17');
        CourseWaitlistItem::create([
            'slug' => 'evening-practice', 'course_title' => 'Вечерняя практика', 'teacher_name' => 'Преподаватель',
            'slot' => 'пн 18:00', 'status' => CourseWaitlistItem::STATUS_COLLECTING, 'is_listed' => true,
        ]);
        $this->actingAs($user);
        $row = 'data-waitlist-row="evening-practice"';

        $this->travelTo(Carbon::parse('2030-06-17 17:59', 'Europe/Moscow'));
        $this->get(route('student.dashboard'))->assertOk()->assertSee($row, false);
        $this->travelTo(Carbon::parse('2030-06-17 18:00', 'Europe/Moscow'));
        $this->get(route('student.dashboard'))->assertOk()->assertSee($row, false);
        $this->travelTo(Carbon::parse('2030-06-17 18:01', 'Europe/Moscow'));
        $this->get(route('student.dashboard'))->assertOk()->assertDontSee($row, false);
    }

    public function test_a_window_starting_next_week_is_not_used_for_an_upcoming_slot_today(): void
    {
        config(['features.availability_windows' => true]);
        $user = User::factory()->create(['timezone' => 'Europe/Moscow']);
        $this->allowMonday($user, '2030-06-24');
        $gate = app(StudentAvailability::class);

        $this->travelTo(Carbon::parse('2030-06-17 17:59', 'Europe/Moscow'));
        $this->assertFalse($gate->allowsSlot($user, 'пн 18:00'));
        $this->travelTo(Carbon::parse('2030-06-17 18:01', 'Europe/Moscow'));
        $this->assertTrue($gate->allowsSlot($user, 'пн 18:00'));
    }
}
