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

    public function test_manager_can_still_use_the_other_student_card_actions(): void
    {
        config([
            'features.b2b_group_payment' => true,
            'features.b2b_group_self_pay' => true,
        ]);
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $groups = $this->card(GroupsRelationManager::class);
        $this->callTable($groups, 'leave', $this->group, []);
        $this->assertNotNull(DB::table('group_user')->where('user_id', $this->student->id)->where('group_id', $this->group->id)->value('left_at'));

        $groups = $this->card(GroupsRelationManager::class)->filterTable('membership', true);
        $this->callTable($groups, 'restore', $this->group, []);
        $this->assertNull(DB::table('group_user')->where('user_id', $this->student->id)->where('group_id', $this->group->id)->value('left_at'));

        $groups = $this->card(GroupsRelationManager::class);
        $this->callTable($groups, 'b2bSelfPay', $this->group, []);
        $this->assertSame(1, (int) DB::table('group_user')->where('user_id', $this->student->id)->where('group_id', $this->group->id)->value('b2b_self_pay'));

        $groups = $this->card(GroupsRelationManager::class);
        $this->callTable($groups, 'b2bGroupCovered', $this->group, []);
        $this->assertSame(0, (int) DB::table('group_user')->where('user_id', $this->student->id)->where('group_id', $this->group->id)->value('b2b_self_pay'));

        $courses = $this->card(CoursesRelationManager::class);
        $this->callTable($courses, 'blocksFromNote', $this->course, [
            'joined_at_block' => 2,
            'left_after_block' => 4,
        ]);
        $pivot = DB::table('course_user')->where('user_id', $this->student->id)->where('course_id', $this->course->id)->first();
        $this->assertSame(2, (int) $pivot->joined_at_block);
        $this->assertSame(4, (int) $pivot->left_after_block);

        DB::table('course_user')->where('user_id', $this->student->id)->where('course_id', $this->course->id)->update([
            'joined_at_block' => null,
            'left_after_block' => null,
        ]);
        $this->card(CoursesRelationManager::class)
            ->callTableBulkAction('blocksFromNoteBulk', [$this->course])
            ->assertHasNoTableBulkActionErrors();

        $grant = LessonAccessGrant::query()->create([
            'user_id' => $this->student->id,
            'lesson_id' => $this->lesson->id,
            'course_id' => $this->course->id,
            'reason' => 'seed',
            'granted_at' => now(),
        ]);
        $this->callTable($this->card(LessonAccessGrantsRelationManager::class), 'revoke_lesson_grant', $grant, []);
        $this->assertNotNull($grant->fresh()->revoked_at);

        $seat = ScheduleAccessGrant::query()->create([
            'user_id' => $this->student->id,
            'schedule_id' => $this->schedule->id,
            'course_id' => $this->course->id,
            'source' => ScheduleAccessGrant::SOURCE_ADMIN,
            'reason' => 'seed seat',
            'granted_at' => now(),
        ]);
        $this->callTable($this->card(ScheduleAccessGrantsRelationManager::class), 'revoke_seat', $seat, []);
        $this->assertNotNull($seat->fresh()->revoked_at);

        $promises = $this->card(PaymentPromisesRelationManager::class);
        $promises->mountTableAction('create_installment');
        $schedule = $promises->instance()->mountedTableActionsData[0]['schedule'];
        foreach ($schedule as $key => $row) {
            $schedule[$key]['amount'] = 1000;
        }
        $promises->setTableActionData([
            'course_id' => $this->course->id,
            'schedule' => $schedule,
        ]);
        $promises->callMountedTableAction();
        $this->assertGreaterThanOrEqual(2, PaymentPromise::query()->where('user_id', $this->student->id)->whereNotNull('installment_group_id')->count());

        $installment = PaymentPromise::query()->where('user_id', $this->student->id)->whereNotNull('installment_group_id')->firstOrFail();
        $this->callTable($this->card(PaymentPromisesRelationManager::class), 'cancel_installment', $installment, []);
        $this->assertSame(PaymentPromise::STATUS_CANCELLED, $installment->fresh()->status);

        $promise = PaymentPromise::query()->create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => 1000,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);
        $this->callTable($this->card(PaymentPromisesRelationManager::class), 'grant_access', $promise, ['access_mode' => 'full']);
        $this->assertSame(1, Payment::query()->where('linked_promise_id', $promise->id)->where('is_conditional', true)->count());

        $this->callTable($this->card(PaymentPromisesRelationManager::class), 'revoke_access', $promise, []);
        $this->assertSame(0, Payment::query()->where('linked_promise_id', $promise->id)->where('is_conditional', true)->count());

        $fulfil = PaymentPromise::query()->create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => 1000,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);
        $this->callTable($this->card(PaymentPromisesRelationManager::class), 'fulfil', $fulfil, [
            'amount' => 1000,
            'start_block' => 1,
            'end_block' => 1,
            'transaction_id' => 'promise_'.$fulfil->id,
            'silent' => true,
        ]);
        $this->assertSame(PaymentPromise::STATUS_FULFILLED, $fulfil->fresh()->status);

        $cancel = PaymentPromise::query()->create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => 1000,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);
        $this->callTable($this->card(PaymentPromisesRelationManager::class), 'cancel_promise', $cancel, []);
        $this->assertSame(PaymentPromise::STATUS_CANCELLED, $cancel->fresh()->status);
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
