<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Membership\MembershipTestCase;

/**
 * «Открытые уроки» в составе подписки: Стандарт/2000 — 3 занятия в месяц,
 * Топ/5000 — 6. Проверяем право, месячную квоту на аккаунт и разделение по тирам.
 *
 * Семь РАЗНЫХ курсов — чтобы квота считалась по аккаунту, а не упиралась в
 * per_course_limit (один курс = одно место).
 */
class MemberOpenLessonsTest extends MembershipTestCase
{
    private User $member;

    /** @var list<Schedule> */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.cross_course_guest_seats', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_top', true);
        config()->set('cross_course_access.per_course_limit', 1);
        config()->set('cross_course_access.max_guests_per_session', 3);

        for ($i = 1; $i <= 7; $i++) {
            $course = Course::factory()->create([
                'guest_visit_enabled' => true,
                'title' => 'Чужой курс '.$i,
            ]);
            $group = Group::factory()->create();
            $course->groups()->attach($group->id);

            $this->sessions[] = Schedule::create([
                'title' => 'Открытое занятие '.$i,
                'course_id' => $course->id,
                'group_id' => $group->id,
                'start' => now()->addDays(30 + $i)->setTime(18, 0),
                'end' => now()->addDays(30 + $i)->setTime(20, 0),
                'link' => 'https://zoom.us/j/999',
            ]);
        }

        $this->member = User::factory()->create();
    }

    /** @test */
    public function club_member_books_three_per_month(): void
    {
        $this->payClub($this->member, 1, MembershipTier::Club); // Стандарт/2000.

        $this->actingAs($this->member)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('одно бесплатное живое занятие');

        $this->book(0)->assertSessionHasNoErrors();
        $this->book(1)->assertSessionHasNoErrors();
        $this->book(2)->assertSessionHasNoErrors();
        $this->assertSame(3, $this->bookedCount());

        // Четвёртое — сверх месячной квоты.
        $this->book(3)->assertSessionHasErrors('guest_seat');
        $this->assertSame(3, $this->bookedCount());
    }

    /** @test */
    public function top_member_books_six_per_month(): void
    {
        $this->payClub($this->member, 1, MembershipTier::Top); // Топ/5000.

        for ($i = 0; $i < 6; $i++) {
            $this->book($i)->assertSessionHasNoErrors();
        }
        $this->assertSame(6, $this->bookedCount());

        $this->book(6)->assertSessionHasErrors('guest_seat');
        $this->assertSame(6, $this->bookedCount());
    }

    private function book(int $index): TestResponse
    {
        return $this->actingAs($this->member)
            ->post(route('student.guest-seat.store', $this->sessions[$index]));
    }

    private function bookedCount(): int
    {
        return ScheduleAccessGrant::query()
            ->where('user_id', $this->member->id)
            ->whereNull('revoked_at')
            ->count();
    }
}
