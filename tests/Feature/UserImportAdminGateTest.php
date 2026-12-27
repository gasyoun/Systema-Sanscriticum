<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Group;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class UserImportAdminGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_accountant_and_manager_cannot_import_students_into_a_group(): void
    {
        Mail::fake();
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $group = Group::query()->create(['name' => 'Группа импорта']);
        $student = User::factory()->create([
            'name' => 'Уже в базе',
            'email' => 'already-imported@example.test',
            'is_admin' => false,
        ]);

        foreach ([Roles::ACCOUNTANT, Roles::MANAGER] as $role) {
            Storage::disk('local')->put('imports/gate-'.$role.'.csv', "Name,Email\nНовый Импорт,new-import-{$role}@example.test\n");
            $actor = User::factory()->create(['role' => $role, 'is_admin' => false]);

            Livewire::actingAs($actor)
                ->test(ListUsers::class)
                ->assertDontSee('Импорт CSV')
                ->call('importFromCsv', [
                    'csv_file' => 'imports/gate-'.$role.'.csv',
                    'group_id' => $group->id,
                ])
                ->assertForbidden();

            $this->assertDatabaseMissing('users', ['email' => 'new-import-'.$role.'@example.test']);
            $this->assertFalse($student->fresh()->groups()->where('groups.id', $group->id)->exists());
        }
    }

    public function test_admin_can_still_import_a_student_into_a_group(): void
    {
        Mail::fake();
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $group = Group::query()->create(['name' => 'Группа админского импорта']);
        Storage::disk('local')->put('imports/admin-gate.csv', "Name,Email\nАдмин Импорт,admin-import@example.test\n");
        $admin = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);

        Livewire::actingAs($admin)
            ->test(ListUsers::class)
            ->assertSee('Импорт CSV')
            ->call('importFromCsv', [
                'csv_file' => 'imports/admin-gate.csv',
                'group_id' => $group->id,
            ])
            ->assertSuccessful();

        $imported = User::query()->where('email', 'admin-import@example.test')->first();
        $this->assertNotNull($imported);
        $this->assertTrue($imported->groups()->where('groups.id', $group->id)->exists());
    }
}
