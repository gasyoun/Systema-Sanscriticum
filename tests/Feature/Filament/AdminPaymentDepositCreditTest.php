<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentResource\Pages\EditPayment;
use App\Filament\Resources\PaymentResource\Pages\ListPayments;
use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ручной платёж в модалке списка «Финансы» бронь не вычитает. Маркер зачёта
 * должен быть сохранённым нулём: null по-прежнему гасит всю предоплату курса.
 */
class AdminPaymentDepositCreditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private User $otherStudent;

    private Course $course;

    private Payment $deposit;

    private Payment $foreignDeposit;

    private Tariff $block;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        Http::fake([
            'enter.tochka.com/*' => Http::response([
                'Data' => [
                    'paymentLink' => 'https://pay.tochka.com/redirect/abc',
                    'paymentLinkId' => 'tochka_tx_admin_pay',
                ],
            ], 200),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $this->student = User::factory()->create();
        $this->otherStudent = User::factory()->create();
        $this->course = Course::factory()->create(['is_active' => true, 'is_visible' => true]);
        $group = Group::create([
            'name' => 'Admin pay group',
            'slug' => 'admin-pay-group-'.$this->course->id,
        ]);
        $this->course->groups()->attach($group->id);

        $this->deposit = Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'amount' => 2000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);
        $this->foreignDeposit = Payment::create([
            'user_id' => $this->otherStudent->id,
            'course_id' => $this->course->id,
            'amount' => 2000,
            'tariff' => 'deposit',
            'status' => 'paid',
        ]);

        $this->block = Tariff::create([
            'course_id' => $this->course->id,
            'type' => 'block',
            'block_number' => 1,
            'title' => 'Блок 1',
            'price' => 4000,
            'is_active' => true,
        ]);
    }

    public function test_paid_list_modal_payment_leaves_the_deposit_for_the_next_checkout(): void
    {
        $this->createListPayment('paid');

        $payment = $this->manualPayment();
        $this->assertSame('paid', $payment->status);
        $this->assertPersistedZeroMarker($payment);
        $this->assertDepositUntouched($this->deposit);
        $this->assertDepositUntouched($this->foreignDeposit);

        $this->checkoutAppliesDepositOnce();
    }

    public function test_pending_list_modal_payment_leaves_the_deposit_when_edited_to_paid(): void
    {
        $this->createListPayment('pending');

        $payment = $this->manualPayment();
        $this->assertSame('pending', $payment->status);
        $this->assertPersistedZeroMarker($payment);
        $this->assertDepositUntouched($this->deposit);

        $this->actingAs($this->admin);
        Livewire::test(EditPayment::class, ['record' => $payment->getRouteKey()])
            ->fillForm(['status' => 'paid'])
            ->call('save')
            ->assertHasNoFormErrors();

        $payment->refresh();
        $this->assertSame('paid', $payment->status);
        $this->assertPersistedZeroMarker($payment);
        $this->assertDepositUntouched($this->deposit);
        $this->assertDepositUntouched($this->foreignDeposit);

        $this->checkoutAppliesDepositOnce();
    }

    public function test_teacher_and_student_cannot_open_the_payment_list(): void
    {
        $teacher = User::factory()->create(['role' => Roles::TEACHER]);

        $this->actingAs($teacher)
            ->get('/admin/payments')
            ->assertForbidden();

        $this->actingAs($this->student)
            ->get('/admin/payments')
            ->assertForbidden();
    }

    private function createListPayment(string $status): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListPayments::class)
            ->callAction('create', data: [
                'user_id' => $this->student->id,
                'course_id' => $this->course->id,
                'tariff' => 'block_1',
                'amount' => 4000,
                'start_block' => 1,
                'end_block' => 1,
                'status' => $status,
            ])
            ->assertHasNoActionErrors();
    }

    private function manualPayment(): Payment
    {
        $payment = Payment::query()
            ->where('user_id', $this->student->id)
            ->where('tariff', 'block_1')
            ->latest('id')
            ->first();

        $this->assertNotNull($payment);

        return $payment;
    }

    private function assertPersistedZeroMarker(Payment $payment): void
    {
        $raw = $payment->getRawOriginal('deposit_credit_applied');
        $this->assertNotNull($raw);
        $this->assertNotSame('', (string) $raw);
        $this->assertSame('0.00', number_format((float) $raw, 2, '.', ''));
        $this->assertNotSame('0.00', number_format((float) $payment->getRawOriginal('amount'), 2, '.', ''));
    }

    private function assertDepositUntouched(Payment $deposit): void
    {
        $deposit->refresh();
        $this->assertNull($deposit->deposit_consumed_at);
        $this->assertTrue($deposit->consumed_amount === null || (float) $deposit->consumed_amount === 0.0);
    }

    private function checkoutAppliesDepositOnce(): void
    {
        $this->actingAs($this->student)
            ->post(route('payment.create'), [
                'oferta_accepted' => '1',
                'pd_consent' => '1',
                'tariff_id' => $this->block->id,
            ])
            ->assertRedirect();

        $order = Payment::query()
            ->where('user_id', $this->student->id)
            ->where('status', 'pending')
            ->where('tariff', 'block_1')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('2000.00', number_format((float) $order->amount, 2, '.', ''));
        $this->assertSame('2000.00', number_format((float) $order->deposit_credit_applied, 2, '.', ''));
        $this->assertDepositUntouched($this->deposit);

        $order->update(['status' => 'paid']);

        $this->deposit->refresh();
        $this->assertSame('2000.00', number_format((float) $this->deposit->consumed_amount, 2, '.', ''));
        $this->assertDepositUntouched($this->foreignDeposit);
    }
}
