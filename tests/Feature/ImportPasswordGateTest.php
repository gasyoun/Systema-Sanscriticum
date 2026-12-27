<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\Auth\AdminLogin;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Mail\StudentWelcomeMail;
use App\Models\User;
use App\Support\LegacyImportPassword;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ImportPasswordGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_import_password_cannot_open_a_session_or_token(): void
    {
        $user = User::factory()->create([
            'email' => 'imported-gate@example.com',
            'password' => Hash::make('sanskrit108'),
            'is_admin' => false,
        ]);

        $this->from(route('login'))->post(route('login.post'), [
            'email' => $user->email,
            'password' => 'sanskrit108',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => LegacyImportPassword::MESSAGE]);
        $this->assertGuest();

        $this->postJson('/shop/login', [
            'email' => $user->email,
            'password' => 'sanskrit108',
        ])->assertStatus(422)
            ->assertJsonPath('message', LegacyImportPassword::MESSAGE);
        $this->assertGuest();

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'sanskrit108',
            'device_name' => 'gate',
        ])->assertStatus(422);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_admin_panel_refuses_the_shared_import_password(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $admin = User::factory()->create([
            'email' => 'admin-import-gate@example.com',
            'password' => Hash::make('sanskrit108'),
            'role' => 'admin',
            'is_admin' => true,
        ]);

        Livewire::test(AdminLogin::class)
            ->fillForm([
                'email' => $admin->email,
                'password' => 'sanskrit108',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
    }

    public function test_ordinary_password_still_logs_in(): void
    {
        $user = User::factory()->create([
            'email' => 'ordinary-gate@example.com',
            'is_admin' => false,
        ]);

        $this->post(route('login.post'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('student.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_csv_import_gives_each_new_student_a_private_password(): void
    {
        Mail::fake();
        Storage::disk('local')->put('imports/password-gate.csv', implode("\n", [
            'Name,Email',
            'Импорт Один,import-one-gate@example.test',
            'Импорт Два,import-two-gate@example.test',
        ]));

        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $this->actingAs($admin);

        $imported = (new ListUsers)->importFromCsv([
            'csv_file' => 'imports/password-gate.csv',
            'group_id' => null,
        ]);

        $this->assertSame(2, $imported);

        foreach (['import-one-gate@example.test', 'import-two-gate@example.test'] as $email) {
            $user = User::query()->where('email', $email)->first();
            $this->assertNotNull($user);
            $this->assertFalse(Hash::check('sanskrit108', $user->password));
            $this->assertNotNull($user->welcome_email_sent_at);
        }

        Mail::assertQueued(StudentWelcomeMail::class, 2);
    }
}
