<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Filament\Pages\Auth\AdminLogin;
use App\Models\MagicLinkToken;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * H1949: an is_admin account never receives a long-lived remember cookie.
 * Password /login already refuses it. Panel login, magic links and social
 * login must refuse it too. Students keep the existing remember behaviour.
 */
class AdminRememberLoginGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_admin_login_never_sets_a_remember_token_even_when_checked(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('secret123'),
            'role' => Roles::ADMIN,
            'remember_token' => null,
        ]);

        Livewire::test(AdminLogin::class)
            ->fillForm([
                'email' => 'admin@example.com',
                'password' => 'secret123',
                'remember' => true,
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($admin);
        $this->assertNull($admin->fresh()->remember_token);
    }

    public function test_admin_magic_link_does_not_set_a_remember_token(): void
    {
        config(['features.newsletter_subscribe' => true]);

        $admin = User::factory()->create([
            'role' => Roles::ADMIN,
            'remember_token' => null,
        ]);
        $plaintext = MagicLinkToken::issueFor($admin, 'newsletter');

        $response = $this->get('/magic/'.$plaintext);

        $response->assertRedirect(route('student.dashboard'));
        $this->assertAuthenticatedAs($admin);
        $this->assertNull($admin->fresh()->remember_token);
        $this->assertFalse($this->responseHasRememberCookie($response));
    }

    public function test_student_magic_link_still_sets_a_remember_token(): void
    {
        config(['features.newsletter_subscribe' => true]);

        $student = User::factory()->create([
            'remember_token' => null,
        ]);
        $plaintext = MagicLinkToken::issueFor($student, 'newsletter');

        $response = $this->get('/magic/'.$plaintext);

        $response->assertRedirect(route('student.dashboard'));
        $this->assertAuthenticatedAs($student);
        $this->assertNotNull($student->fresh()->remember_token);
        $this->assertTrue($this->responseHasRememberCookie($response));
    }

    public function test_admin_social_login_does_not_set_a_remember_token(): void
    {
        config(['services.google.client_id' => 'test-google-client']);

        $admin = User::factory()->create([
            'email' => 'admin-social@example.com',
            'role' => Roles::ADMIN,
            'remember_token' => null,
        ]);

        $socialUser = (new SocialiteUser)->setRaw([
            'sub' => 'google-admin-1',
            'email' => 'admin-social@example.com',
            'name' => 'Admin',
            'email_verified' => true,
        ])->map([
            'id' => 'google-admin-1',
            'email' => 'admin-social@example.com',
            'name' => 'Admin',
        ]);

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $response = $this->get('/auth/google/callback');

        $response->assertRedirect(route('student.dashboard'));
        $this->assertAuthenticatedAs($admin);
        $this->assertNull($admin->fresh()->remember_token);
        $this->assertFalse($this->responseHasRememberCookie($response));
    }

    private function responseHasRememberCookie($response): bool
    {
        return collect($response->headers->getCookies())
            ->map->getName()
            ->contains(fn (string $name) => str_starts_with($name, 'remember_web_'));
    }
}
