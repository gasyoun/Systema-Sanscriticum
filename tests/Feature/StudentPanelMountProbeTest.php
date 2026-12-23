<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\Helpdesk;
use App\Filament\Resources\InboundEmailResource\Pages\ListInboundEmails;
use App\Models\ChatMessage;
use App\Models\InboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StudentPanelMountProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_probe_student_panel_mounts(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        InboundEmail::query()->create([
            'message_id' => 'probe-inbound-1',
            'from_email' => 'secret-sender@example.test',
            'from_name' => 'Secret Sender',
            'subject' => 'Probe inbound subject',
            'text' => 'Probe inbound body',
            'status' => InboundEmail::STATUS_QUEUED,
            'received_at' => now(),
        ]);

        $peer = User::factory()->create(['name' => 'Secret Helpdesk Student', 'role' => null]);
        ChatMessage::query()->create([
            'user_id' => $peer->id,
            'role' => 'user',
            'text' => 'Secret helpdesk body',
            'is_read' => false,
            'source' => 'web',
        ]);

        $student = User::factory()->create(['role' => null, 'is_admin' => false]);
        $this->actingAs($student);

        foreach ([ListInboundEmails::class, Helpdesk::class] as $component) {
            try {
                $html = Livewire::test($component)->html();
                fwrite(STDERR, $component.' RENDERED len='.strlen($html).' email='.(str_contains($html, 'secret-sender@example.test') ? '1' : '0').' peer='.(str_contains($html, 'Secret Helpdesk Student') ? '1' : '0').' body='.(str_contains($html, 'Secret helpdesk body') ? '1' : '0')."\n");
            } catch (\Throwable $e) {
                fwrite(STDERR, $component.' BLOCKED '.get_class($e).' '.$e->getMessage()."\n");
            }
        }

        auth()->logout();
        try {
            $html = Livewire::test(ListInboundEmails::class)->html();
            fwrite(STDERR, 'GUEST RENDERED len='.strlen($html).' email='.(str_contains($html, 'secret-sender@example.test') ? '1' : '0')."\n");
        } catch (\Throwable $e) {
            fwrite(STDERR, 'GUEST BLOCKED '.get_class($e).' '.$e->getMessage()."\n");
        }

        $this->get('/admin/inbound-emails')->assertStatus(403);

        $this->assertTrue(true);
    }
}
