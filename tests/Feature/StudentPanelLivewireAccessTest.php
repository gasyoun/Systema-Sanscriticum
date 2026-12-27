<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Helpdesk;
use App\Filament\Resources\InboundEmailResource\Pages\ListInboundEmails;
use App\Models\ChatMessage;
use App\Models\InboundEmail;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Панель режет студента на HTTP, но /livewire/update несёт только web.
 * Гейт «не преподаватель» пропускал студента и гостя к письмам поддержки
 * и к списку диалогов.
 */
class StudentPanelLivewireAccessTest extends TestCase
{
    use RefreshDatabase;

    private const SENDER = 'secret-sender@example.test';

    private const PEER = 'Secret Helpdesk Student';

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        InboundEmail::query()->create([
            'message_id' => 'panel-gate-inbound-1',
            'from_email' => self::SENDER,
            'from_name' => 'Secret Sender',
            'subject' => 'Panel gate subject',
            'text' => 'Panel gate body',
            'status' => InboundEmail::STATUS_QUEUED,
            'received_at' => now(),
        ]);

        $peer = User::factory()->create(['name' => self::PEER, 'role' => null]);
        ChatMessage::query()->create([
            'user_id' => $peer->id,
            'role' => 'user',
            'text' => 'Secret helpdesk body',
            'is_read' => false,
            'source' => 'web',
        ]);
    }

    public function test_student_cannot_mount_support_inbox_or_helpdesk(): void
    {
        $this->actingAs(User::factory()->create(['role' => null, 'is_admin' => false]));

        Livewire::test(ListInboundEmails::class)->assertForbidden();
        Livewire::test(Helpdesk::class)->assertForbidden();
        Livewire::test(Dashboard::class)->assertForbidden();
    }

    public function test_guest_cannot_mount_the_inbound_email_list(): void
    {
        Livewire::test(ListInboundEmails::class)->assertForbidden();
        Livewire::test(Helpdesk::class)->assertForbidden();
    }

    public function test_teacher_still_cannot_mount_helpdesk(): void
    {
        $teacher = Teacher::query()->create([
            'name' => 'Препод панели',
            'email' => 'panel-gate-teacher@example.test',
        ]);
        $this->actingAs(User::factory()->create([
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]));

        Livewire::test(Helpdesk::class)->assertForbidden();
        Livewire::test(ListInboundEmails::class)->assertForbidden();
    }

    public function test_manager_still_opens_helpdesk_and_inbound_mail(): void
    {
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        Livewire::test(ListInboundEmails::class)->assertSee(self::SENDER);
        Livewire::test(Helpdesk::class)->assertSee(self::PEER);
    }

    public function test_legacy_admin_fixture_still_opens_helpdesk(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(Helpdesk::class)->assertOk();
    }
}
