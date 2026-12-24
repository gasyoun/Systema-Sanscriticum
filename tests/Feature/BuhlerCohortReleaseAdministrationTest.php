<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\BuhlerCohortRelease;
use App\Models\BuhlerCohortReleaseState;
use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use App\Services\Access\BuhlerCohortReleaseStateReader;
use App\Services\Access\BuhlerCohortReleaseStateWriter;
use App\Support\BuhlerLessonPages;
use App\Support\Impersonation;
use App\Support\Roles;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class BuhlerCohortReleaseAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private Group $group;

    private User $student;

    private User $owner;

    private CarbonImmutable $confirmedAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->course = Course::factory()->create(['slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true]);
        $this->group = Group::factory()->create(['status' => Group::STATUS_ACTIVE]);
        $this->course->groups()->attach($this->group->id);
        $this->student = User::factory()->create();
        $this->student->groups()->attach($this->group->id);
        $this->owner = User::factory()->create(['role' => Roles::SUPER_ADMIN]);
        $this->confirmedAt = CarbonImmutable::now('UTC')->subMinute()->startOfSecond();
    }

    private function record(int $generation, int $chapter = 30, bool $enabled = true, bool $correction = false): BuhlerCohortReleaseState
    {
        return app(BuhlerCohortReleaseStateWriter::class)->record(
            $this->course->id, $this->group->id, $generation, $chapter,
            $this->confirmedAt, 'synthetic-confirmation-20261222', $enabled, $correction,
        );
    }

    public function test_reader_denies_unknown_disabled_unrelated_and_withdrawn_students(): void
    {
        $reader = app(BuhlerCohortReleaseStateReader::class);
        $this->assertNull($reader->forStudent($this->student, $this->course));

        $this->actingAs($this->owner);
        $this->record(0, enabled: false);
        $this->assertNull($reader->forStudent($this->student, $this->course));

        $active = $this->record(1);
        $this->assertSame($active->id, $reader->forStudent($this->student, $this->course)?->id);
        $this->assertSame(30, $reader->forStudent($this->student, $this->course)?->last_completed_chapter);
        $this->assertSame($this->owner->id, $active->actor_id);
        $this->assertTrue($this->confirmedAt->equalTo($active->fresh()->confirmed_at));

        $this->assertNull($reader->forStudent(User::factory()->create(), $this->course));
        $this->assertNull($reader->forStudent($this->student, Course::factory()->create()));
        $this->student->groups()->updateExistingPivot($this->group->id, ['left_at' => now()]);
        $this->assertNull($reader->forStudent($this->student, $this->course));
    }

    public function test_ambiguous_membership_does_not_take_only_enabled_group(): void
    {
        $this->actingAs($this->owner);
        $this->record(0);
        $other = Group::factory()->create();
        $this->course->groups()->attach($other->id);
        $this->student->groups()->attach($other->id);

        $this->assertNull(app(BuhlerCohortReleaseStateReader::class)->forStudent($this->student, $this->course));
    }

    public function test_revocation_does_not_fallback_and_history_is_immutable(): void
    {
        $this->actingAs($this->owner);
        $original = $this->record(0);
        $revocation = $this->record(1, enabled: false);
        $this->assertSame(2, $revocation->generation);
        $this->assertDatabaseCount('buhler_cohort_release_states', 2);
        $this->assertNull(app(BuhlerCohortReleaseStateReader::class)->forStudent($this->student, $this->course));
        $this->expectException(LogicException::class);
        $original->update(['enabled' => false]);
    }

    public function test_writer_denies_student_teacher_admin_and_impersonated_superadmin(): void
    {
        foreach (['student', Roles::TEACHER, Roles::ADMIN, Roles::SUPER_ADMIN] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            if ($role === Roles::SUPER_ADMIN) {
                $this->withSession([Impersonation::SESSION_IMPERSONATOR => $this->owner->id]);
            }
            try {
                $this->record(0);
                $this->fail('Unauthorized writer changed release state.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
            $this->assertDatabaseCount('buhler_cohort_release_states', 0);
        }
    }

    public function test_stale_generation_and_nonsequential_advance_rejected_until_explicit_correction(): void
    {
        $this->actingAs($this->owner);
        $this->record(0);
        foreach ([[0, 31], [1, 33], [1, 29]] as [$generation, $chapter]) {
            try {
                $this->record($generation, $chapter);
                $this->fail('Invalid change was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('buhler_cohort_release_states', 1);
            }
        }
        $corrected = $this->record(1, 29, correction: true);
        $this->assertSame(29, $corrected->last_completed_chapter);
        $this->assertSame(30, $this->record(2, 30)->last_completed_chapter);
    }

    public function test_group_must_be_linked_to_exact_canonical_course(): void
    {
        $this->actingAs($this->owner);
        $otherGroup = Group::factory()->create();
        $this->expectException(ValidationException::class);
        app(BuhlerCohortReleaseStateWriter::class)->record(
            $this->course->id, $otherGroup->id, 0, 30,
            $this->confirmedAt, 'synthetic-confirmation-20261222', false, false,
        );
    }

    public function test_course_group_and_actor_deletion_preserve_audit_without_reviving_reused_ids(): void
    {
        $this->actingAs($this->owner);
        $original = $this->record(0);
        $courseId = $this->course->id;
        $groupId = $this->group->id;
        $actorId = $this->owner->id;
        $slug = $this->course->slug;

        $this->owner->delete();
        $this->group->delete();
        $this->course->delete();

        $this->assertDatabaseMissing('users', ['id' => $actorId]);
        $this->assertDatabaseMissing('groups', ['id' => $groupId]);
        $this->assertDatabaseMissing('courses', ['id' => $courseId]);
        $this->assertDatabaseHas('buhler_cohort_release_states', [
            'id' => $original->id, 'course_id' => $courseId, 'group_id' => $groupId,
            'actor_id' => $actorId, 'live_course_id' => null, 'live_group_id' => null,
        ]);

        $recreatedCourse = Course::factory()->create(['id' => $courseId, 'slug' => $slug, 'is_active' => true]);
        $recreatedGroup = Group::factory()->create(['id' => $groupId, 'status' => Group::STATUS_ACTIVE]);
        $recreatedCourse->groups()->attach($recreatedGroup->id);
        $this->student->groups()->attach($recreatedGroup->id);
        $this->assertNull(app(BuhlerCohortReleaseStateReader::class)->forStudent($this->student, $recreatedCourse));
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));

        $this->expectException(ValidationException::class);
        $this->record(1);
    }

    public function test_archived_or_forming_cohort_never_provides_new_preview(): void
    {
        $reader = app(BuhlerCohortReleaseStateReader::class);
        $this->actingAs($this->owner);
        $this->record(0);
        $this->assertNotNull($reader->forStudent($this->student, $this->course));
        foreach ([Group::STATUS_ARCHIVED, Group::STATUS_FORMING] as $status) {
            $this->group->update(['status' => $status]);
            $this->assertNull($reader->forStudent($this->student, $this->course));
            try {
                $this->record(1, 31);
                $this->fail('Inactive group accepted a new enabled release.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('buhler_cohort_release_states', 1);
            }
        }

        // An explicit disabled checkpoint remains authoritative after reactivation.
        $this->record(1, enabled: false);
        $this->group->update(['status' => Group::STATUS_ACTIVE]);
        $this->assertNull($reader->forStudent($this->student, $this->course));
    }

    public function test_filament_action_creates_only_disabled_snapshot_by_default(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(BuhlerCohortRelease::class)
            ->set('data.group_id', $this->group->id)
            ->set('data.last_completed_chapter', 30)
            ->set('data.confirmed_at', $this->confirmedAt->format('Y-m-d H:i:s'))
            ->set('data.evidence', 'synthetic-confirmation-20261222')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('buhler_cohort_release_states', [
            'course_id' => $this->course->id, 'group_id' => $this->group->id,
            'actor_id' => $this->owner->id, 'last_completed_chapter' => 30, 'enabled' => false,
        ]);
    }
}
