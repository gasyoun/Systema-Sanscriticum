<?php

declare(strict_types=1);

namespace Tests\Feature\GuestSeats;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\RelationManagers\ScheduleAccessGrantsRelationManager;
use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use App\Services\Access\GuestSeatAdminGranter;
use App\Services\Access\ScheduleGate;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Ручная выдача гостевого места менеджером (админка → карточка студента).
 * Отличия от самозаписи: причина обязательна, квота и флаг курса не мешают,
 * студенту ничего не отправляется.
 */
class AdminGrantTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private Course $course;

    private Schedule $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => Roles::ADMIN]);
        $this->student = User::factory()->create();

        $this->course = Course::factory()->create(['guest_visit_enabled' => false]);
        $group = Group::factory()->create();
        $this->course->groups()->attach($group->id);

        $this->session = Schedule::create([
            'title' => 'Занятие чужой группы',
            'course_id' => $this->course->id,
            'group_id' => $group->id,
            'start' => now()->addDays(3)->setTime(19, 0),
            'end' => now()->addDays(3)->setTime(21, 0),
            'link' => 'https://zoom.us/j/777',
        ]);
    }

    /** @test */
    public function grant_requires_a_reason(): void
    {
        $this->expectException(ValidationException::class);

        try {
            app(GuestSeatAdminGranter::class)->grant($this->student, $this->session, $this->admin, '   ');
        } finally {
            $this->assertDatabaseCount('schedule_access_grants', 0);
        }
    }

    /** @test */
    public function grant_opens_the_door_even_for_a_course_without_the_flag(): void
    {
        $grant = app(GuestSeatAdminGranter::class)->grant(
            $this->student,
            $this->session,
            $this->admin,
            'Куратор разрешил прийти на занятие чужой группы',
        );

        $this->assertSame(ScheduleAccessGrant::SOURCE_ADMIN, $grant->source);
        $this->assertSame($this->admin->id, $grant->granted_by);
        $this->assertSame($this->course->id, $grant->course_id);
        $this->assertTrue(app(ScheduleGate::class)->canJoin($this->student, $this->session));
    }

    /** @test */
    public function repeated_grant_is_idempotent(): void
    {
        $granter = app(GuestSeatAdminGranter::class);
        $granter->grant($this->student, $this->session, $this->admin, 'первый раз');
        $granter->grant($this->student, $this->session, $this->admin, 'второй раз');

        $this->assertSame(1, ScheduleAccessGrant::query()
            ->where('user_id', $this->student->id)
            ->where('schedule_id', $this->session->id)
            ->count());
    }

    /** @test */
    public function revoke_closes_the_door_and_records_who_did_it(): void
    {
        $grant = app(GuestSeatAdminGranter::class)->grant(
            $this->student,
            $this->session,
            $this->admin,
            'по договорённости',
        );

        app(GuestSeatAdminGranter::class)->revoke($grant, $this->admin);

        $grant->refresh();
        $this->assertNotNull($grant->revoked_at);
        $this->assertSame($this->admin->id, $grant->revoked_by);
        $this->assertFalse(app(ScheduleGate::class)->canJoin($this->student, $this->session));
    }

    /** @test */
    public function grant_does_not_notify_the_student(): void
    {
        Notification::fake();

        app(GuestSeatAdminGranter::class)->grant(
            $this->student,
            $this->session,
            $this->admin,
            'тихая выдача',
        );

        Notification::assertNothingSent();
    }

    /** @test */
    public function relation_manager_is_registered_on_the_student_card(): void
    {
        $this->assertContains(
            ScheduleAccessGrantsRelationManager::class,
            UserResource::getRelations(),
        );
    }
}
