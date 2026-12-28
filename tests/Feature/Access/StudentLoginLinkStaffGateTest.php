<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Filament\Resources\AccessAttemptResource\Pages\ListAccessAttempts;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\AccessAttempt;
use App\Models\MagicLinkToken;
use App\Models\User;
use App\Services\Access\StudentUnblockService;
use App\Services\Bot\UnblockBotCommand;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StudentLoginLinkStaffGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_cannot_issue_a_login_link_or_reset_a_staff_password(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $manager = User::factory()->create(['role' => Roles::MANAGER, 'is_admin' => false]);
        $student = User::factory()->create(['email' => 'pupil-login-link@example.test']);

        foreach ([Roles::ADMIN, Roles::SUPER_ADMIN, Roles::TEACHER, Roles::MANAGER, Roles::ACCOUNTANT] as $role) {
            $staff = User::factory()->create([
                'role' => $role,
                'is_admin' => in_array($role, [Roles::ADMIN, Roles::SUPER_ADMIN], true),
                'password' => 'staff-password-stays',
            ]);
            $hash = $staff->password;

            Livewire::actingAs($manager)
                ->test(ListUsers::class)
                ->assertTableActionHidden('unblock', $staff);

            try {
                app(StudentUnblockService::class)->unblock($staff, $manager->id, true);
                $this->fail('Staff unblock must be refused for '.$role);
            } catch (AuthorizationException) {
                // Отказ до записи токена и до смены пароля.
            }

            $this->assertSame($hash, $staff->fresh()->password);
            $this->assertSame(0, MagicLinkToken::query()->where('user_id', $staff->id)->count());
        }

        Livewire::actingAs($manager)
            ->test(ListUsers::class)
            ->assertTableActionVisible('unblock', $student)
            ->callTableAction('unblock', $student, data: [
                'send_email' => false,
                'send_messengers' => false,
                'reset_password' => false,
            ]);

        $this->assertSame(1, MagicLinkToken::query()
            ->where('user_id', $student->id)
            ->where('purpose', StudentUnblockService::MAGIC_PURPOSE)
            ->count());
    }

    public function test_access_attempt_and_bot_refuse_a_staff_account(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $manager = User::factory()->create(['role' => Roles::MANAGER, 'is_admin' => false]);
        $admin = User::factory()->create([
            'role' => Roles::ADMIN,
            'is_admin' => true,
            'email' => 'admin-login-link@example.test',
            'password' => 'admin-password-stays',
        ]);
        $hash = $admin->password;
        $attempt = AccessAttempt::query()->create([
            'user_id' => $admin->id,
            'email' => $admin->email,
            'kind' => AccessAttempt::KIND_RESET_THROTTLED,
        ]);

        Livewire::actingAs($manager)
            ->test(ListAccessAttempts::class)
            ->assertTableActionHidden('unblock', $attempt);

        $reply = app(UnblockBotCommand::class)->replyForCommand($manager, '/unblock '.$admin->email);
        $this->assertSame('Ссылка для входа выдаётся только ученику.', $reply);
        $this->assertStringNotContainsString('/login-link/', $reply);

        $this->assertSame($hash, $admin->fresh()->password);
        $this->assertSame(0, MagicLinkToken::query()->where('user_id', $admin->id)->count());
        $this->assertNull($attempt->fresh()->handled_at);
    }

    public function test_an_already_issued_staff_login_link_does_not_sign_anyone_in(): void
    {
        $admin = User::factory()->create([
            'role' => Roles::ADMIN,
            'is_admin' => true,
        ]);
        $token = MagicLinkToken::issueFor($admin, StudentUnblockService::MAGIC_PURPOSE, 60);

        $this->get('/login-link/'.$token)
            ->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull(MagicLinkToken::findActive($token, StudentUnblockService::MAGIC_PURPOSE));
    }
}
