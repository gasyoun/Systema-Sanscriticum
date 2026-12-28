<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\CourseWaitlistItem;
use App\Models\Group;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ArchivedCourseDebtPayTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_course_promise_payment_does_not_open_the_bank(): void
    {
        Http::fake();
        [$course, $user, $promise] = $this->debtPromise();
        $course->update(['is_active' => false]);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee(route('student.debt.promise.pay', $promise), false);

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect(route('student.dashboard').'#debts')
            ->assertSessionHas('error', 'Курс недоступен для оплаты.');

        $this->assertSame(0, Payment::query()->where('user_id', $user->id)->where('status', 'pending')->count());
        Http::assertNothingSent();
        $this->actingAs($user)->get('/c/'.$course->slug)->assertNotFound();
    }

    public function test_archived_course_pay_all_does_not_open_the_bank(): void
    {
        Http::fake();
        [$course, $user] = $this->debtPromise();
        $course->update(['is_active' => false]);

        $this->actingAs($user)
            ->post(route('student.debt.course.pay-all', $course))
            ->assertRedirect(route('student.dashboard').'#debts')
            ->assertSessionHas('error', 'Курс недоступен для оплаты.');

        $this->assertSame(0, Payment::query()->where('user_id', $user->id)->where('status', 'pending')->count());
        Http::assertNothingSent();
    }

    public function test_active_course_promise_payment_still_opens_the_bank(): void
    {
        Http::fake([
            '*/payments_with_receipt' => Http::response([
                'Data' => ['paymentLink' => 'https://pay.tochka.test/active-debt', 'paymentLinkId' => 'pl-active'],
            ], 200),
        ]);
        [$course, $user, $promise] = $this->debtPromise();

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect('https://pay.tochka.test/active-debt');

        $this->assertDatabaseHas('payments', [
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 3000,
            'status' => 'pending',
        ]);
    }

    public function test_active_two_block_debt_bundle_still_opens_the_bank(): void
    {
        Http::fake([
            '*/payments_with_receipt' => Http::response([
                'Data' => ['paymentLink' => 'https://pay.tochka.test/bundle-debt', 'paymentLinkId' => 'pl-bundle'],
            ], 200),
        ]);
        [$course, $user] = $this->twoBlockDebt();

        $this->actingAs($user)
            ->post(route('student.debt.course.pay-bundle', $course))
            ->assertRedirect('https://pay.tochka.test/bundle-debt');

        $this->assertDatabaseHas('payments', [
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 8000,
            'status' => 'pending',
            'start_block' => 3,
            'end_block' => 4,
        ]);
    }

    public function test_archived_course_bundle_payment_does_not_open_the_bank(): void
    {
        Http::fake();
        [$course, $user] = $this->twoBlockDebt();
        $user->forceFill(['prana_balance' => 40])->save();
        $course->update(['is_active' => false]);

        $this->actingAs($user)
            ->post(route('student.debt.course.pay-bundle', $course), ['prana_amount' => 10])
            ->assertRedirect(route('student.dashboard').'#debts')
            ->assertSessionHas('error', 'Курс недоступен для оплаты.');

        $this->assertSame(0, Payment::query()->where('user_id', $user->id)->where('status', 'pending')->count());
        $this->assertSame(40, (int) $user->fresh()->prana_balance);
        Http::assertNothingSent();
    }

    public function test_course_archived_after_the_first_purchase_check_does_not_open_the_bank(): void
    {
        Http::fake();
        [$course, $user, $promise] = $this->debtPromise();
        $courseFinds = 0;
        $lockedAfterArchive = false;

        DB::listen(function ($query) use ($course, &$courseFinds, &$lockedAfterArchive): void {
            if (! str_contains($query->sql, 'from "courses" where "courses"."id" = ? limit 1')) {
                return;
            }

            $courseFinds++;
            if ($courseFinds === 1) {
                Course::query()->whereKey($course->id)->update(['is_active' => false]);

                return;
            }

            $lockedAfterArchive = $courseFinds === 2 && ! (bool) Course::query()->whereKey($course->id)->value('is_active');
        });

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect(route('student.dashboard').'#debts')
            ->assertSessionHas('error', 'Курс недоступен для оплаты.');

        $this->assertGreaterThanOrEqual(2, $courseFinds);
        $this->assertTrue($lockedAfterArchive);
        $this->assertSame(0, Payment::query()->where('user_id', $user->id)->where('status', 'pending')->count());
        Http::assertNothingSent();
    }

    public function test_waitlist_closed_after_the_first_purchase_check_does_not_open_the_bank(): void
    {
        Http::fake();
        [$course, $user, $promise] = $this->debtPromise();
        $course->update(['is_active' => false, 'is_visible' => true]);
        $item = CourseWaitlistItem::query()->create([
            'slug' => 'archived-debt-waitlist-race',
            'course_title' => $course->title,
            'teacher_name' => 'Преподаватель',
            'course_id' => $course->id,
            'status' => CourseWaitlistItem::STATUS_PAYMENT_OPEN,
            'is_listed' => true,
        ]);
        $waitlistChecks = 0;
        $lockedAfterClose = false;

        DB::listen(function ($query) use ($item, &$waitlistChecks, &$lockedAfterClose): void {
            if (! str_contains($query->sql, 'exists(select * from "course_waitlist_items"')) {
                return;
            }

            $waitlistChecks++;
            if ($waitlistChecks === 1) {
                CourseWaitlistItem::query()->whereKey($item->id)->update([
                    'status' => CourseWaitlistItem::STATUS_CLOSED,
                ]);

                return;
            }

            $lockedAfterClose = $waitlistChecks === 2
                && CourseWaitlistItem::query()->whereKey($item->id)->value('status') === CourseWaitlistItem::STATUS_CLOSED;
        });

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect(route('student.dashboard').'#debts')
            ->assertSessionHas('error', 'Курс недоступен для оплаты.');

        $this->assertSame(2, $waitlistChecks);
        $this->assertTrue($lockedAfterClose);
        $this->assertSame(0, Payment::query()->where('user_id', $user->id)->where('status', 'pending')->count());
        Http::assertNothingSent();
    }

    public function test_foreign_promise_payment_is_refused(): void
    {
        Http::fake();
        [$course, $user, $promise] = $this->debtPromise();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertForbidden();

        $this->assertSame(0, Payment::query()->where('course_id', $course->id)->where('status', 'pending')->count());
        $this->assertSame($user->id, $promise->fresh()->user_id);
        Http::assertNothingSent();
    }

    public function test_hidden_active_course_still_accepts_a_debt_payment(): void
    {
        Http::fake([
            '*/payments_with_receipt' => Http::response([
                'Data' => ['paymentLink' => 'https://pay.tochka.test/hidden-debt', 'paymentLinkId' => 'pl-hidden'],
            ], 200),
        ]);
        [$course, $user, $promise] = $this->debtPromise();
        $course->update(['is_visible' => false]);

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect('https://pay.tochka.test/hidden-debt');

        $this->assertDatabaseHas('payments', [
            'user_id' => $user->id,
            'course_id' => $course->id,
            'status' => 'pending',
        ]);
    }

    public function test_closed_waitlist_does_not_accept_a_debt_payment(): void
    {
        Http::fake();
        [$course, $user, $promise] = $this->debtPromise();
        $course->update(['is_active' => false, 'is_visible' => true]);
        CourseWaitlistItem::query()->create([
            'slug' => 'archived-debt-waitlist-closed',
            'course_title' => $course->title,
            'teacher_name' => 'Преподаватель',
            'course_id' => $course->id,
            'status' => CourseWaitlistItem::STATUS_CLOSED,
            'is_listed' => true,
        ]);

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect(route('student.dashboard').'#debts')
            ->assertSessionHas('error', 'Курс недоступен для оплаты.');

        $this->assertSame(0, Payment::query()->where('user_id', $user->id)->where('status', 'pending')->count());
        Http::assertNothingSent();
    }

    public function test_waitlist_payment_open_still_accepts_a_debt_payment(): void
    {
        Http::fake([
            '*/payments_with_receipt' => Http::response([
                'Data' => ['paymentLink' => 'https://pay.tochka.test/waitlist-debt', 'paymentLinkId' => 'pl-wait'],
            ], 200),
        ]);
        [$course, $user, $promise] = $this->debtPromise();
        $course->update(['is_active' => false, 'is_visible' => true]);
        CourseWaitlistItem::query()->create([
            'slug' => 'archived-debt-waitlist-open',
            'course_title' => $course->title,
            'teacher_name' => 'Преподаватель',
            'course_id' => $course->id,
            'status' => CourseWaitlistItem::STATUS_PAYMENT_OPEN,
            'is_listed' => true,
        ]);

        $this->actingAs($user)
            ->post(route('student.debt.promise.pay', $promise))
            ->assertRedirect('https://pay.tochka.test/waitlist-debt');

        $this->assertDatabaseHas('payments', [
            'user_id' => $user->id,
            'course_id' => $course->id,
            'status' => 'pending',
        ]);
    }

    /**
     * @return array{0: Course, 1: User, 2: PaymentPromise}
     */
    private function debtPromise(): array
    {
        $course = Course::factory()->create([
            'title' => 'Курс архивного долга '.uniqid(),
            'is_active' => true,
            'is_visible' => true,
        ]);
        $group = Group::create(['name' => 'Поток '.$course->id]);
        $course->groups()->attach($group);

        $user = User::factory()->create();
        $user->groups()->attach($group);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 1000,
            'status' => 'paid',
            'tariff' => 'block_1',
            'deposit_credit_applied' => 0,
        ]);
        $promise = PaymentPromise::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'promised_at' => now()->addWeek()->toDateString(),
            'amount' => 3000,
            'status' => PaymentPromise::STATUS_ACTIVE,
        ]);

        return [$course, $user, $promise];
    }

    /**
     * @return array{0: Course, 1: User}
     */
    private function twoBlockDebt(): array
    {
        $course = Course::factory()->create([
            'title' => 'Курс бандла '.uniqid(),
            'is_active' => true,
            'is_visible' => true,
        ]);
        CourseBlock::factory()->for($course)->create(['number' => 1]);
        CourseBlock::factory()->for($course)->create(['number' => 2]);
        CourseBlock::factory()->for($course)->create(['number' => 3]);
        CourseBlock::factory()->for($course)->current()->create(['number' => 4]);

        $user = User::factory()->create();
        foreach ([1, 2] as $block) {
            Payment::create([
                'user_id' => $user->id,
                'course_id' => $course->id,
                'amount' => 4000,
                'tariff' => 'block_'.$block,
                'status' => 'paid',
                'start_block' => $block,
                'end_block' => $block,
                'is_conditional' => false,
                'deposit_credit_applied' => 0,
            ]);
        }
        Tariff::create([
            'course_id' => $course->id,
            'title' => 'Блок 3',
            'type' => 'block',
            'block_number' => 3,
            'price' => 4000,
            'is_active' => true,
        ]);
        Tariff::create([
            'course_id' => $course->id,
            'title' => 'Блок 4',
            'type' => 'block',
            'block_number' => 4,
            'price' => 4000,
            'is_active' => true,
        ]);

        return [$course, $user];
    }
}
