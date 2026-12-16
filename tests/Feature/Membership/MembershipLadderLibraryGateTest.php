<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Гейт «с 01-12 библиотека — часть „Оптимального“»: LadderV2 + ClubEntitlement
 * внутри `StudentController::library()`.
 *
 * Зачем отдельный файл. Вся сюита пинует лестницу ВЫКЛЮЧЕННОЙ (phpunit.xml,
 * `MEMBERSHIP_LADDER_V2_ENABLED=false`): её тесты писались под контракт «до
 * лестницы», и включение по дате 01-12-2026 уронило девять чужих тестов в день
 * старта. Здесь — единственное место, где проверяется ВКЛЮЧЁННАЯ лестница на
 * живом маршруте: без членства библиотека уводит на страницу апгрейда
 * (ADR-0018 п.7), с активным членством — открыта, а при выключенной лестнице
 * прежнее поведение сохраняется.
 */
class MembershipLadderLibraryGateTest extends TestCase
{
    use RefreshDatabase;

    private function enableHybrid(): void
    {
        config(['features.cabinet_hybrid' => true]);
    }

    private function studentWithRecordingCourse(): User
    {
        $user = User::factory()->create();
        $group = Group::create(['name' => 'G-ladder-library']);
        $user->groups()->attach($group);

        $course = Course::factory()->create([
            'is_active' => true,
            'format' => 'recorded',
        ]);
        $course->groups()->attach($group);

        Lesson::factory()->create([
            'course_id' => $course->id,
            'group_id' => $group->id,
            'title' => 'Лекция 1',
            'sort_order' => 1,
            'is_free' => true,
        ]);

        return $user;
    }

    private function activateLadder(): void
    {
        config([
            'features.club_membership' => true,
            'membership.ladder_v2.override' => true,
        ]);
    }

    public function test_library_redirects_to_upgrade_without_membership_when_the_ladder_is_on(): void
    {
        $this->enableHybrid();
        $this->activateLadder();

        // Группа без оплаты — это не «купленные записи»: полка owned требует
        // платёж в PAID_STATUSES (ADR-0018 п.5), поэтому здесь именно апгрейд.
        $user = $this->studentWithRecordingCourse();

        $this->actingAs($user)
            ->get(route('student.library'))
            ->assertRedirect(route('membership.upgrade', ['from' => 'library']));
    }

    public function test_library_stays_open_for_an_active_member_when_the_ladder_is_on(): void
    {
        $this->enableHybrid();
        $this->activateLadder();

        $user = $this->studentWithRecordingCourse();
        ClubMembership::query()->create([
            'user_id' => $user->id,
            'term_months' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'grace_until' => now()->addDays(4),
            'grace_days' => 3,
            'source' => ClubMembership::SOURCE_MANUAL,
        ]);

        $this->actingAs($user)
            ->get(route('student.library'))
            ->assertOk();
    }

    public function test_library_stays_open_without_membership_while_the_ladder_is_off(): void
    {
        $this->enableHybrid();
        config(['membership.ladder_v2.override' => false]);

        $user = $this->studentWithRecordingCourse();

        $this->actingAs($user)
            ->get(route('student.library'))
            ->assertOk();
    }
}
