<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentProofStaffGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_staff_can_download_a_stored_proof(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('paypal-proofs/claim.jpg', 'proof-bytes');
        $payment = $this->paymentWithProof('paypal-proofs/claim.jpg');

        foreach ([Roles::ADMIN, Roles::MANAGER, Roles::ACCOUNTANT] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $response = $this->actingAs($user)->get(route('paypal.proof', $payment));
            $response->assertOk();
            $this->assertSame('proof-bytes', $response->streamedContent());
        }
    }

    public function test_teacher_and_student_cannot_download_a_proof(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('bank-proofs/claim.jpg', 'proof-bytes');
        $payment = $this->paymentWithProof('bank-proofs/claim.jpg');

        foreach ([Roles::TEACHER, 'student'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)
                ->get(route('paypal.proof', $payment))
                ->assertForbidden();
        }
    }

    public function test_guest_is_sent_to_login(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('paypal-proofs/claim.jpg', 'proof-bytes');
        $payment = $this->paymentWithProof('paypal-proofs/claim.jpg');

        $this->get(route('paypal.proof', $payment))->assertRedirect();
    }

    public function test_parent_directory_proof_path_is_not_downloaded(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('secret.txt', 'do-not-send');
        $payment = $this->paymentWithProof('../secret.txt');
        $admin = User::factory()->create(['role' => Roles::ADMIN]);

        $this->actingAs($admin)
            ->get(route('paypal.proof', $payment))
            ->assertNotFound();
    }

    private function paymentWithProof(string $path): Payment
    {
        return Payment::create([
            'user_id' => User::factory()->create()->id,
            'amount' => 1000,
            'tariff' => 'full',
            'status' => 'pending',
            'proof_path' => $path,
        ]);
    }
}
