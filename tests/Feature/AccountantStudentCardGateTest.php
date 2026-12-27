<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Resources\UserResource\RelationManagers\CoursesRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\GroupsRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\LessonAccessGrantsRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\PaymentPromisesRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\ScheduleAccessGrantsRelationManager;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AccountantStudentCardGateTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Lesson $lesson;

    private Schedule $schedule;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->student = User::factory()->create(['name' => 'Card Student']);
        $this->course = Course::factory()->create(['title' => 'Card Course', 'is_active' => true]);
        $this->lesson = Lesson::factory()->create([
            'course_id' => $this->course->id,
            'title' => 'Card Lesson',
            'is_published' => true,
        ]);
        $this->schedule = Schedule::query()->create([
            'course_id' => $this->course->id,
            'title' => 'Card Class',
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHour(),
        ]);
        $this->group = Group::create(['name' => 'Card Group']);
        $this->group->courses()->attach($this->course->id);
        $this->student->groups()->attach($this->group->id);
        $this->student->courses()->attach($this->course->id, [
            'status' => 'Записался',
            'note' => 'вход с 2 блока',
        ]);
    }

    public function test_accountant_cannot_change_access_groups_or_blocks_on_the_student_card(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::ACCOUNTANT]));

        $lessons = $this->card(LessonAccessGrantsRelationManager::class);
        $lessons->assertOk();
        $this->callTable($lessons, 'grant_lesson', null, [
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'reason' => 'accountant',
        ]);
        $this->assertSame(0, LessonAccessGrant::query()->where('user_id', $this->student->id)->count());

        $seats = $this->card(ScheduleAccessGrantsRelationManager::class);
        $this->callTable($seats, 'grant_seat', null, [
            'course_id' => $this->course->id,
            'schedule_id' => $this->schedule->id,
            'reason' => 'accountant seat',
        ]);
        $this->assertSame(0, ScheduleAccessGrant::query()->where('user_id', $this->student->id)->count());

        $promise = PaymentPromise::query()->create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => 1000,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);
        $promises = $this->card(PaymentPromisesRelationManager::class);
        $this->callTable($promises, 'grant_access', $promise, ['access_mode' => 'full']);
        $this->assertSame(0, Payment::query()->where('user_id', $this->student->id)->where('is_conditional', true)->count());

        $groups = $this->card(GroupsRelationManager::class);
        $this->callTable($groups, 'leave', $this->group, []);
        $this->assertNull(DB::table('group_user')->where('user_id', $this->student->id)->where('group_id', $this->group->id)->value('left_at'));

        $courses = $this->card(CoursesRelationManager::class);
        $this->callTable($courses, 'blocksFromNote', $this->course, [
            'joined_at_block' => 2,
            'left_after_block' => 4,
        ]);
        $pivot = DB::table('course_user')->where('user_id', $this->student->id)->where('course_id', $this->course->id)->first();
        $this->assertNull($pivot->joined_at_block);
        $this->assertNull($pivot->left_after_block);
    }

    public function test_manager_can_still_grant_a_lesson_and_a_guest_seat_from_the_student_card(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $lessons = $this->card(LessonAccessGrantsRelationManager::class);
        $this->callTable($lessons, 'grant_lesson', null, [
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'reason' => 'manager',
        ]);
        $this->assertSame(1, LessonAccessGrant::query()->where('user_id', $this->student->id)->count());

        $seats = $this->card(ScheduleAccessGrantsRelationManager::class);
        $this->callTable($seats, 'grant_seat', null, [
            'course_id' => $this->course->id,
            'schedule_id' => $this->schedule->id,
            'reason' => 'manager seat',
        ]);
        $this->assertSame(1, ScheduleAccessGrant::query()->where('user_id', $this->student->id)->count());
    }

    public function test_admin_can_still_grant_a_lesson_from_the_edit_card(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $lessons = Livewire::test(LessonAccessGrantsRelationManager::class, [
            'ownerRecord' => $this->student,
            'pageClass' => EditUser::class,
        ]);
        $this->callTable($lessons, 'grant_lesson', null, [
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'reason' => 'admin',
        ]);
        $this->assertSame(1, LessonAccessGrant::query()->where('user_id', $this->student->id)->count());
    }

    /** @param  class-string  $manager */
    private function card(string $manager): Testable
    {
        return Livewire::test($manager, [
            'ownerRecord' => $this->student,
            'pageClass' => ViewUser::class,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function callTable(Testable $card, string $action, mixed $record, array $data): void
    {
        if ($record === null) {
            $card->mountTableAction($action);
        } else {
            $card->mountTableAction($action, $record);
        }

        if ($card->instance()->mountedTableActions === []) {
            return;
        }

        if ($data !== []) {
            $card->setTableActionData($data);
        }

        $card->callMountedTableAction();
    }
}
