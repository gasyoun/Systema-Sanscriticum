<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Самозапись на гостевое место из кабинета: «одно бесплатное занятие на курс».
 */
class SelfBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $guestCourse;

    private Group $guestGroup;

    private Schedule $session;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.cross_course_guest_seats', true);
        config()->set('cross_course_access.per_course_limit', 1);
        config()->set('cross_course_access.max_guests_per_session', 5);

        $this->guestCourse = Course::factory()->create(['guest_visit_enabled' => true]);
        $this->guestGroup = Group::factory()->create();
        $this->guestCourse->groups()->attach($this->guestGroup->id);

        $this->session = $this->makeSession($this->guestCourse, $this->guestGroup);

        $this->student = User::factory()->create();

        // Блок доступен только покупавшим курсы: без этой строки самозапись
        // отсекается на входе (см. PaidStudentOnlyTest).
        Payment::create([
            'user_id' => $this->student->id,
            'course_id' => Course::factory()->create()->id,
            'amount' => 4800,
            'tariff' => 'block_1',
            'status' => 'paid',
        ]);
    }

    private function makeSession(Course $course, Group $group, int $daysAhead = 1): Schedule
    {
        return Schedule::create([
            'title' => 'Занятие '.$course->id,
            'course_id' => $course->id,
            'group_id' => $group->id,
            'start' => now()->addDays($daysAhead)->setTime(18, 0),
            'end' => now()->addDays($daysAhead)->setTime(20, 0),
            'link' => 'https://zoom.us/j/'.$course->id,
        ]);
    }

    /** @test */
    public function student_books_a_seat_and_it_becomes_self_service_grant(): void
    {
        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->session))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('schedule_access_grants', [
            'user_id' => $this->student->id,
            'schedule_id' => $this->session->id,
            'course_id' => $this->guestCourse->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'revoked_at' => null,
        ]);
    }

    /** @test */
    public function second_booking_on_the_same_course_is_refused(): void
    {
        $this->actingAs($this->student)->post(route('student.guest-seat.store', $this->session));

        $second = $this->makeSession($this->guestCourse, $this->guestGroup, 3);

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $second))
            ->assertSessionHasErrors('guest_seat');

        $this->assertSame(1, ScheduleAccessGrant::query()->where('user_id', $this->student->id)->count());
    }

    /** @test */
    public function second_booking_in_the_same_month_is_refused_without_subscription(): void
    {
        $this->actingAs($this->student)->post(route('student.guest-seat.store', $this->session));

        $otherCourse = Course::factory()->create(['guest_visit_enabled' => true]);
        $otherGroup = Group::factory()->create();
        $otherCourse->groups()->attach($otherGroup->id);
        $otherSession = $this->makeSession($otherCourse, $otherGroup, 2);

        // Без подписки — 1 открытый урок в месяц на аккаунт.
        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $otherSession))
            ->assertSessionHasErrors('guest_seat');

        $this->assertSame(1, ScheduleAccessGrant::query()->where('user_id', $this->student->id)->count());
    }

    /** @test */
    public function cancellation_returns_the_right_to_book_again(): void
    {
        $this->actingAs($this->student)->post(route('student.guest-seat.store', $this->session));

        $this->actingAs($this->student)
            ->delete(route('student.guest-seat.destroy', $this->session))
            ->assertSessionHasNoErrors();

        $this->assertNotNull(
            ScheduleAccessGrant::query()
                ->where('user_id', $this->student->id)
                ->where('schedule_id', $this->session->id)
                ->value('revoked_at')
        );

        $another = $this->makeSession($this->guestCourse, $this->guestGroup, 4);

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $another))
            ->assertSessionHasNoErrors();
    }

    /** @test */
    public function course_without_the_flag_cannot_be_booked(): void
    {
        $this->guestCourse->forceFill(['guest_visit_enabled' => false])->save();

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->session))
            ->assertSessionHasErrors('guest_seat');

        $this->assertDatabaseCount('schedule_access_grants', 0);
    }

    /** @test */
    public function enrolled_student_cannot_book_a_seat_on_own_course(): void
    {
        $this->guestGroup->users()->attach($this->student->id);

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->session))
            ->assertSessionHasErrors('guest_seat');

        $this->assertDatabaseCount('schedule_access_grants', 0);
    }

    /** @test */
    public function full_session_refuses_new_guests(): void
    {
        config()->set('cross_course_access.max_guests_per_session', 1);

        $first = User::factory()->create();
        ScheduleAccessGrant::create([
            'user_id' => $first->id,
            'schedule_id' => $this->session->id,
            'course_id' => $this->guestCourse->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'granted_at' => now(),
        ]);

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->session))
            ->assertSessionHasErrors('guest_seat');

        $this->assertSame(1, ScheduleAccessGrant::query()->where('schedule_id', $this->session->id)->count());
    }

    /** @test */
    public function double_click_creates_exactly_one_seat(): void
    {
        $this->actingAs($this->student)->post(route('student.guest-seat.store', $this->session));
        $this->actingAs($this->student)->post(route('student.guest-seat.store', $this->session));

        $this->assertSame(1, ScheduleAccessGrant::query()
            ->where('user_id', $this->student->id)
            ->where('schedule_id', $this->session->id)
            ->count());
    }

    /** @test */
    public function routes_are_dark_when_the_feature_flag_is_off(): void
    {
        config()->set('features.cross_course_guest_seats', false);

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->session))
            ->assertNotFound();

        $this->assertDatabaseCount('schedule_access_grants', 0);
    }

    /** @test */
    public function past_session_cannot_be_booked(): void
    {
        $past = Schedule::create([
            'title' => 'Прошедшее',
            'course_id' => $this->guestCourse->id,
            'group_id' => $this->guestGroup->id,
            'start' => now()->subDays(2),
            'end' => now()->subDays(2)->addHours(2),
            'link' => 'https://zoom.us/j/past',
        ]);

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $past))
            ->assertSessionHasErrors('guest_seat');
    }
}
