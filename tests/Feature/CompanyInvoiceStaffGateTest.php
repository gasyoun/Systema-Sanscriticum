<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\MarketingSetting;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyInvoiceStaffGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_staff_can_open_a_company_invoice(): void
    {
        $payment = $this->invoice();

        foreach ([Roles::ADMIN, Roles::MANAGER, Roles::ACCOUNTANT] as $role) {
            $staff = User::factory()->create([
                'role' => $role,
                'is_admin' => $role === Roles::ADMIN,
            ]);

            $this->actingAs($staff)
                ->get(route('invoice.print', $payment))
                ->assertOk()
                ->assertSee('ООО Ромашка');
        }
    }

    public function test_teacher_and_another_student_cannot_open_a_company_invoice(): void
    {
        $payment = $this->invoice();

        $teacher = User::factory()->create(['role' => Roles::TEACHER]);
        $this->actingAs($teacher)
            ->get(route('invoice.print', $payment))
            ->assertForbidden();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)
            ->get(route('invoice.print', $payment))
            ->assertForbidden();
    }

    public function test_invoice_owner_can_still_open_the_print_page(): void
    {
        $payment = $this->invoice();
        $owner = User::query()->findOrFail($payment->user_id);

        $this->actingAs($owner)
            ->get(route('invoice.print', $payment))
            ->assertOk()
            ->assertSee('ООО Ромашка');
    }

    private function invoice(): Payment
    {
        MarketingSetting::flushCached();
        config([
            'billing.company_invoice.enabled' => true,
            'billing.legal' => [
                'name' => 'ИП Тестов',
                'inn' => '123456789012',
                'address' => 'г. Москва',
                'bank_name' => 'АО Тестбанк',
                'bik' => '044525225',
                'account' => '40802810100000000001',
                'corr_account' => '30101810400000000225',
            ],
        ]);

        $course = Course::factory()->create();
        $tariff = Tariff::factory()->for($course)->block(2)->create(['price' => 4800]);
        $this->post(route('invoice.claim.store', $tariff), [
            'name' => 'Анна',
            'email' => 'anna-staff-invoice@example.test',
            'company_name' => 'ООО Ромашка',
            'inn' => '7707083893',
            'legal_address' => 'Москва',
        ]);

        return Payment::query()->where('provider', Payment::PROVIDER_INVOICE)->latest()->firstOrFail();
    }
}
