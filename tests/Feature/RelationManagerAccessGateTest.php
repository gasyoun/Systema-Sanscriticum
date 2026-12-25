<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\StudentGroupResource\Pages\ViewStudentGroup;
use App\Filament\Resources\StudentGroupResource\RelationManagers\StudentsRelationManager;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Resources\UserResource\RelationManagers\PaymentsRelationManager;
use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RelationManagerAccessGateTest extends TestCase
{
    use RefreshDatabase;

    private const COURSE = 'Secret Paid Course Probe';

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Victim Payment Owner']);
        $course = Course::factory()->create(['title' => self::COURSE]);
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $this->owner->id,
            'course_id' => $course->id,
            'amount' => 4817,
            'tariff' => 'full',
            'status' => 'paid',
        ]));

        $this->admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_student_and_guest_cannot_read_another_students_payments(): void
    {
        $this->actingAs(User::factory()->create(['role' => null, 'is_admin' => false]));
        Livewire::test(PaymentsRelationManager::class, [
            'ownerRecord' => $this->owner,
            'pageClass' => ViewUser::class,
        ])->assertForbidden();

        auth()->logout();
        Livewire::test(PaymentsRelationManager::class, [
            'ownerRecord' => $this->owner,
            'pageClass' => ViewUser::class,
        ])->assertForbidden();
    }

    public function test_teacher_cannot_read_a_student_payment_card(): void
    {
        $teacher = Teacher::query()->create([
            'name' => 'Препод карточки',
            'email' => 'teacher-relation@example.test',
        ]);
        $this->actingAs(User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]));

        Livewire::test(PaymentsRelationManager::class, [
            'ownerRecord' => $this->owner,
            'pageClass' => ViewUser::class,
        ])->assertForbidden();
    }

    public function test_staff_who_can_open_the_user_card_still_see_payments(): void
    {
        foreach ([Roles::ADMIN, Roles::MANAGER, Roles::ACCOUNTANT] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'is_admin' => $role === Roles::ADMIN]));

            Livewire::test(PaymentsRelationManager::class, [
                'ownerRecord' => $this->owner,
                'pageClass' => ViewUser::class,
            ])
                ->assertOk()
                ->assertSee(self::COURSE);
        }
    }

    public function test_teacher_sees_only_their_own_group_roster(): void
    {
        $ownTeacher = Teacher::query()->create(['name' => 'Свой', 'email' => 'own-roster@example.test']);
        $otherTeacher = Teacher::query()->create(['name' => 'Чужой', 'email' => 'other-roster@example.test']);
        $ownUser = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $ownTeacher->id]);

        $ownCourse = Course::factory()->create(['teacher_id' => $ownTeacher->id]);
        $otherCourse = Course::factory()->create(['teacher_id' => $otherTeacher->id]);
        $ownGroup = Group::create(['name' => 'Своя группа']);
        $otherGroup = Group::create(['name' => 'Чужая группа']);
        $ownGroup->courses()->attach($ownCourse->id);
        $otherGroup->courses()->attach($otherCourse->id);

        $classmate = User::factory()->create(['name' => 'Visible Roster Student']);
        $stranger = User::factory()->create(['name' => 'Hidden Roster Student']);
        $ownGroup->users()->attach($classmate->id);
        $otherGroup->users()->attach($stranger->id);

        $this->actingAs($ownUser);
        Livewire::test(StudentsRelationManager::class, [
            'ownerRecord' => $ownGroup,
            'pageClass' => ViewStudentGroup::class,
        ])
            ->assertOk()
            ->assertSee('Visible Roster Student');

        Livewire::test(StudentsRelationManager::class, [
            'ownerRecord' => $otherGroup,
            'pageClass' => ViewStudentGroup::class,
        ])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => null, 'is_admin' => false]));
        Livewire::test(StudentsRelationManager::class, [
            'ownerRecord' => $ownGroup,
            'pageClass' => ViewStudentGroup::class,
        ])->assertForbidden();
    }

    public function test_admin_payment_card_still_renders(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(PaymentsRelationManager::class, [
            'ownerRecord' => $this->owner,
            'pageClass' => ViewUser::class,
        ])
            ->assertOk()
            ->assertSee(self::COURSE);
    }
}
