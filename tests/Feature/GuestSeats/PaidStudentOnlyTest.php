<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use App\Services\Access\GuestSeatAdminGranter;
use App\Services\Access\ScheduleGate;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Блок «Бесплатное знакомство» — только для тех, кто уже покупал курсы.
 *
 * Бесплатные курсы в зачёт не идут: за них нет реального платежа с ненулевой
 * суммой. Прямой POST мимо витрины закрыт тем же предикатом.
 */
class PaidStudentOnlyTest extends TestCase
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
        config()->set('cross_course_access.require_paid_purchase', true);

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
    }

    private function pay(array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'user_id' => $this->student->id,
            'course_id' => $this->ownCourse->id,
            'amount' => 4800,
            'tariff' => 'block_1',
            'status' => 'paid',
        ], $overrides));
    }

    /** @test */
    public function student_who_never_paid_does_not_see_the_block(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие')
            ->assertDontSee('Чужой курс про Пранаяму');
    }

    /** @test */
    public function payer_sees_the_block(): void
    {
        $this->pay();

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('одно бесплатное живое занятие')
            ->assertSee('Чужой курс про Пранаяму');
    }

    /** @test */
    public function free_course_zero_amount_does_not_count_as_a_purchase(): void
    {
        $this->pay(['amount' => 0, 'tariff' => 'free']);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие');
    }

    /** @test */
    public function promise_payment_does_not_count_as_a_purchase(): void
    {
        $this->pay(['is_conditional' => true]);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие');
    }

    /** @test */
    public function trial_payment_does_not_count_as_a_course_purchase(): void
    {
        $this->pay(['tariff' => 'trial']);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие');
    }

    /** @test */
    public function unpaid_status_does_not_count(): void
    {
        $this->pay(['status' => 'pending']);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee('одно бесплатное живое занятие');
    }

    /** @test */
    public function non_payer_cannot_book_by_direct_post(): void
    {
        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->guestSession))
            ->assertRedirect()
            ->assertSessionHasErrors('guest_seat');

        $this->assertDatabaseCount('schedule_access_grants', 0);
    }

    /** @test */
    public function payer_can_book_by_direct_post(): void
    {
        $this->pay();

        $this->actingAs($this->student)
            ->post(route('student.guest-seat.store', $this->guestSession))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('schedule_access_grants', [
            'user_id' => $this->student->id,
            'schedule_id' => $this->guestSession->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'revoked_at' => null,
        ]);
    }

    /** @test */
    public function restriction_can_be_lifted_by_config(): void
    {
        config()->set('cross_course_access.require_paid_purchase', false);

        $this->actingAs($this->student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('одно бесплатное живое занятие');
    }

    /** @test */
    public function admin_grant_is_not_limited_by_the_purchase_rule(): void
    {
        // Студент без единого платежа: ручная выдача всё равно открывает дверь.
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        app(GuestSeatAdminGranter::class)->grant(
            $this->student,
            $this->guestSession,
            $admin,
            'куратор разрешил разовое посещение',
        );

        $this->assertTrue(
            app(ScheduleGate::class)->canJoin($this->student, $this->guestSession)
        );
    }
}
