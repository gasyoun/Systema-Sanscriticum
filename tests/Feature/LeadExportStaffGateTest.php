<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadExportStaffGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_manager_can_download_the_lead_export(): void
    {
        foreach ([Roles::ADMIN, Roles::MANAGER] as $role) {
            $staff = User::factory()->create(['role' => $role]);

            $this->actingAs($staff)
                ->get('/admin/leads/export')
                ->assertOk();
        }
    }

    public function test_accountant_teacher_and_student_cannot_download_the_lead_export(): void
    {
        foreach ([Roles::ACCOUNTANT, Roles::TEACHER, null] as $role) {
            $user = User::factory()->create($role === null ? [] : ['role' => $role]);

            $this->actingAs($user)
                ->get('/admin/leads/export')
                ->assertForbidden();
        }
    }
}
