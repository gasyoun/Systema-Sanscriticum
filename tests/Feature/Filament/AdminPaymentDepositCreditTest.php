<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentResource\Pages\CreatePayment;
use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPaymentDepositCreditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_admin_paid_payment_leaves_an_unapplied_deposit(): void
    {
        [$admin, $student, $course, $deposit] = $this->fixture();
        $this->actingAs($admin);

        Livewire::test(CreatePayment::class)
            ->fillForm($this->form($student, $course, 'paid'))
            ->call('create')
            ->assertHasNoFormErrors();

        $payment = $this->coursePayment($student);
        $this->assertSame('paid', $payment->status);
        $this->assertSame(4000.0, (float) $payment->amount);
        $this->assertSame(0.0, (float) $payment->deposit_credit_applied);

        $deposit->refresh();
        $this->assertNull($deposit->deposit_consumed_at);
        $this->assertSame(0.0, (float) ($deposit->consumed_amount ?? 0));
    }

    public function test_admin_pending_payment_marked_paid_leaves_an_unapplied_deposit(): void
    {
        [$admin, $student, $course, $deposit] = $this->fixture();
        $this->actingAs($admin);

        Livewire::test(CreatePayment::class)
            ->fillForm($this->form($student, $course, 'pending'))
            ->call('create')
            ->assertHasNoFormErrors();

        $payment = $this->coursePayment($student);
        $this->assertSame('pending', $payment->status);
        $this->assertSame(0.0, (float) $payment->deposit_credit_applied);

        $payment->update(['status' => 'paid']);

        $deposit->refresh();
        $this->assertNull($deposit->deposit_consumed_at);
        $this->assertSame(0.0, (float) ($deposit->consumed_amount ?? 0));
    }

    public function test_legacy_payment_without_a_marker_still_consumes_the_deposit(): void
    {
        [, $student, $course, $deposit] = $this->fixture();

        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 4000,
            'tariff' => 'block_1',
            'status' => 'paid',
            'start_block' => 1,
            'end_block' => 1,
            'is_conditional' => false,
        ]);

        $deposit->refresh();
        $this->assertNotNull($deposit->deposit_consumed_at);
        $this->assertSame(2000.0, (float) $deposit->consumed_amount);
    }

    /** @return array{0: User, 1: User, 2: Course, 3: Payment} */
    private function fixture(): array
    {
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $student = User::factory()->create();
        $course = Course::factory()->create(['is_active' => true]);
        $group = Group::create([
            'name' => 'Admin deposit group '.$course->id,
            'slug' => 'admin-deposit-'.$course->id,
        ]);
        $course->groups()->attach($group->id);

        $deposit = Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 2000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        return [$admin, $student, $course, $deposit];
    }

    /** @return array<string, mixed> */
    private function form(User $student, Course $course, string $status): array
    {
        return [
            'user_id' => $student->id,
            'course_id' => $course->id,
            'tariff' => 'block_1',
            'amount' => 4000,
            'start_block' => 1,
            'end_block' => 1,
            'status' => $status,
        ];
    }

    private function coursePayment(User $student): Payment
    {
        return Payment::query()
            ->where('user_id', $student->id)
            ->where('tariff', 'block_1')
            ->firstOrFail();
    }
}
