<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use App\Services\Access\ScheduleGate;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Гейт «можно ли войти на живое занятие» (01-12-2026): к прежним основаниям
 * (сотрудник / занятие без группы / участник группы) добавлено гостевое место.
 * Регресс важнее новизны: гейт защищает платный контент.
 */
class ScheduleGateTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private Group $group;

    private Schedule $schedule;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->course = Course::factory()->create(['guest_visit_enabled' => true]);
        $this->group = Group::factory()->create();
        $this->course->groups()->attach($this->group->id);

        $this->schedule = Schedule::create([
            'title' => 'Санскрит live',
            'course_id' => $this->course->id,
            'group_id' => $this->group->id,
            'start' => now()->addDay()->setTime(18, 0),
            'end' => now()->addDay()->setTime(20, 0),
            'link' => 'https://zoom.us/j/123456',
        ]);

        $this->student = User::factory()->create();
    }

    private function gate(): ScheduleGate
    {
        return app(ScheduleGate::class);
    }

    /** @test */
    public function staff_can_join_any_class(): void
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        $this->assertTrue($this->gate()->canJoin($admin, $this->schedule));
    }

    /** @test */
    public function group_member_can_join(): void
    {
        $this->group->users()->attach($this->student->id);

        $this->assertTrue($this->gate()->canJoin($this->student, $this->schedule));
        $this->actingAs($this->student)
            ->get(route('class.join', $this->schedule))
            ->assertRedirect('https://zoom.us/j/123456');
    }

    /** @test */
    public function groupless_class_is_open_to_any_authenticated_user(): void
    {
        $this->schedule->forceFill(['group_id' => null])->save();

        $this->assertTrue($this->gate()->canJoin($this->student, $this->schedule));
    }

    /** @test */
    public function foreign_student_without_seat_gets_403(): void
    {
        $this->assertFalse($this->gate()->canJoin($this->student, $this->schedule));

        $this->actingAs($this->student)
            ->get(route('class.join', $this->schedule))
            ->assertForbidden();
    }

    /** @test */
    public function granted_guest_joins_and_redirects_to_zoom(): void
    {
        ScheduleAccessGrant::create([
            'user_id' => $this->student->id,
            'schedule_id' => $this->schedule->id,
            'course_id' => $this->course->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'granted_at' => now(),
        ]);

        $this->assertTrue($this->gate()->canJoin($this->student, $this->schedule));

        $this->actingAs($this->student)
            ->get(route('class.join', $this->schedule))
            ->assertRedirect('https://zoom.us/j/123456');

        $this->assertDatabaseHas('schedule_join_clicks', [
            'schedule_id' => $this->schedule->id,
            'user_id' => $this->student->id,
        ]);
    }

    /** @test */
    public function revoked_seat_closes_the_door(): void
    {
        ScheduleAccessGrant::create([
            'user_id' => $this->student->id,
            'schedule_id' => $this->schedule->id,
            'course_id' => $this->course->id,
            'source' => ScheduleAccessGrant::SOURCE_SELF,
            'granted_at' => now(),
            'revoked_at' => now(),
        ]);

        $this->assertFalse($this->gate()->canJoin($this->student, $this->schedule));

        $this->actingAs($this->student)
            ->get(route('class.join', $this->schedule))
            ->assertForbidden();
    }

    /** @test */
    public function expired_seat_closes_the_door(): void
    {
        ScheduleAccessGrant::create([
            'user_id' => $this->student->id,
            'schedule_id' => $this->schedule->id,
            'course_id' => $this->course->id,
            'source' => ScheduleAccessGrant::SOURCE_ADMIN,
            'granted_at' => now()->subDay(),
            'expires_at' => now()->subHour(),
        ]);

        $this->assertFalse($this->gate()->canJoin($this->student, $this->schedule));
    }

    /** @test */
    public function trashed_class_is_not_found(): void
    {
        $this->schedule->delete();

        $this->actingAs($this->student)
            ->get(route('class.join', $this->schedule->id))
            ->assertNotFound();
    }
}
