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
 * Кабинет: каталог «Бесплатное знакомство» на дашборде и гостевое занятие
 * в расписании (01-12-2026).
 */
class CabinetGuestSeatsTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $ownCourse;

    private Group $ownGroup;

    private Course $guestCourse;

    private Group $guestGroup;

    private Schedule $guestSession;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.cross_course_guest_seats', true);

        $this->ownCourse = Course::factory()->create();
        $this->ownGroup = Group::factory()->create();
        $this->ownCourse->groups()->attach($this->ownGroup->id);

        $this->guestCourse = Course::factory()->create([
            'guest_visit_enabled' => true,
            'title' => 'Чужой курс про Пранаяму',
        ]);
        $this->guestGroup = Group::factory()->create();
        $this->guestCourse->groups()->attach($this->guestGroup->id);

        $this->guestSession = Schedule::create([
            'title' => 'Гостевое занятие по пранаяме',
            'course_id' => $this->guestCourse->id,
            'group_id' => $this->guestGroup->id,
            'start' => now()->addDays(2)->setTime(18, 0),
            'end' => now()->addDays(2)->setTime(20, 0),
            'link' => 'https://zoom.us/j/999',
        ]);

        $this->student = User::factory()->create();
        $this->ownGroup->users()->attach($this->student->id);

        // Студент — покупатель (блок гостевых мест только для таких).
        Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->ownCourse->id,
            'amount' => 4800,
            'tariff' => 'block_1',
            'status' => 'paid',
        ]);
    }

    private function bookSeat(): ScheduleAccessGrant
    {
        return ScheduleAccessGrant::create([
            'user_id' => $this->student->id,
            'schedule_id' => $this->guestSession->id,
            'course_id' => $this->guestCourse->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'granted_at' => now(),
        ]);
    }

    /** @test */
    public function dashboard_offers_the_guest_course(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Бесплатное знакомство')
            ->assertSee('Чужой курс про Пранаяму')
            ->assertSee('Занять место');
    }

    /** @test */
    public function hybrid_home_offers_the_guest_course(): void
    {
        config()->set('features.cabinet_hybrid', true);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Бесплатное знакомство')
            ->assertSee('Чужой курс про Пранаяму')
            ->assertSee('Занять место');
    }

    /** @test */
    public function dashboard_hides_the_course_once_the_right_is_used(): void
    {
        $this->bookSeat();

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('Бесплатное знакомство');
    }

    /** @test */
    public function dashboard_hides_catalogue_when_flag_is_off(): void
    {
        config()->set('features.cross_course_guest_seats', false);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('Бесплатное знакомство');
    }

    /** @test */
    public function dashboard_ignores_courses_without_the_admin_flag(): void
    {
        $this->guestCourse->forceFill(['guest_visit_enabled' => false])->save();

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('Бесплатное знакомство');
    }

    /** @test */
    public function calendar_shows_granted_foreign_session_with_badge(): void
    {
        $this->bookSeat();

        $this->actingAs($this->student)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertSee('Гостевое занятие по пранаяме')
            ->assertSee('Гостевое место')
            ->assertSee('Освободить место');
    }

    /** @test */
    public function calendar_hides_foreign_session_without_a_seat(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertDontSee('Гостевое занятие по пранаяме');
    }

    /** @test */
    public function calendar_hides_attendance_notices_for_guest_cards(): void
    {
        config()->set('features.attendance_notices', true);
        $this->bookSeat();

        $this->actingAs($this->student)
            ->get(route('student.calendar'))
            ->assertOk()
            ->assertSee('Гостевое место')
            ->assertDontSee('Если не сможете быть как обычно');
    }
}
