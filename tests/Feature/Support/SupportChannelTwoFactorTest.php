<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\SupportConversation;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use App\Support\Roles;
use App\Support\SupportChannelAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Helpdesk lives on the Filament panel, so an admin session without a passed
 * second factor must not subscribe to any support conversation channel.
 * The student owner stays unchanged. Tests call the same predicate that
 * /broadcasting/auth uses: the null broadcaster in phpunit skips that route.
 */
class SupportChannelTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_without_two_factor_cannot_listen_to_a_support_conversation(): void
    {
        config()->set('security.two_factor_enforced', true);
        $this->bootChannelSession();

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $thread = SupportConversation::create([
            'guest_token' => 'tok-guest',
            'status' => SupportConversation::STATUS_OPEN,
        ]);

        $this->assertTrue(app(TwoFactorService::class)->requiredFor($admin));
        $this->assertFalse(SupportChannelAuth::canAccess($admin, $thread->id));
    }

    public function test_admin_who_passed_two_factor_can_listen_to_a_support_conversation(): void
    {
        config()->set('security.two_factor_enforced', true);
        $this->bootChannelSession();

        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $thread = SupportConversation::create([
            'guest_token' => 'tok-guest',
            'status' => SupportConversation::STATUS_OPEN,
        ]);

        session([TwoFactorService::SESSION_PASSED => $admin->id]);

        $this->assertTrue(SupportChannelAuth::canAccess($admin, $thread->id));
    }

    public function test_student_owner_can_still_listen_without_two_factor(): void
    {
        config()->set('security.two_factor_enforced', true);
        $this->bootChannelSession();

        $student = User::factory()->create();
        $thread = SupportConversation::create([
            'user_id' => $student->id,
            'status' => SupportConversation::STATUS_OPEN,
        ]);

        $this->assertTrue(SupportChannelAuth::canAccess($student, $thread->id));
        $this->assertFalse(SupportChannelAuth::canAccess(User::factory()->create(), $thread->id));
    }

    private function bootChannelSession(): void
    {
        $session = $this->app['session']->driver();
        $session->start();
        request()->setLaravelSession($session);
    }
}
