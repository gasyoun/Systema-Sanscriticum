<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use App\Services\Access\GuestSeatBooker;
use App\Services\Access\GuestSeatEligibility;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Membership\MembershipTestCase;

/**
 * «Открытые уроки» в составе подписки: Стандарт/2000 — 3 занятия в месяц,
 * Топ/5000 — 6. Проверяем право, месячную квоту на аккаунт и разделение по тирам.
 *
 * Тест идёт через сервисы напрямую (не через дашборд): каталог на главной
 * ограничен горизонтом 21 день, а месячная квота от горизонта не зависит.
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
                'is_active' => true,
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
    public function club_member_gets_three_per_month(): void
    {
        $this->payClub($this->member, 1, MembershipTier::Club); // Стандарт/2000.

        $eligibility = app(GuestSeatEligibility::class);
        $this->assertTrue($eligibility->canSelfBook($this->member));
        $this->assertSame(3, $eligibility->monthlyQuotaFor($this->member));

        $booker = app(GuestSeatBooker::class);
        for ($i = 0; $i < 3; $i++) {
            $booker->book($this->member, $this->sessions[$i]);
        }
        $this->assertSame(3, $this->bookedCount());

        $this->expectException(ValidationException::class);
        $booker->book($this->member, $this->sessions[3]);
    }

    /** @test */
    public function top_member_gets_six_per_month(): void
    {
        $this->payClub($this->member, 1, MembershipTier::Top); // Топ/5000.

        $eligibility = app(GuestSeatEligibility::class);
        $this->assertSame(6, $eligibility->monthlyQuotaFor($this->member));

        $booker = app(GuestSeatBooker::class);
        for ($i = 0; $i < 6; $i++) {
            $booker->book($this->member, $this->sessions[$i]);
        }
        $this->assertSame(6, $this->bookedCount());

        $this->expectException(ValidationException::class);
        $booker->book($this->member, $this->sessions[6]);
    }

    private function bookedCount(): int
    {
        return ScheduleAccessGrant::query()
            ->where('user_id', $this->member->id)
            ->whereNull('revoked_at')
            ->count();
    }
}
