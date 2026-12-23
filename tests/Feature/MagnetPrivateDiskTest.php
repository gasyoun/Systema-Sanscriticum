<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SubscriberMagnet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MagnetPrivateDiskTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_link_downloads_an_active_subscriber_magnet(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('subscriber-magnets/gift.pdf', 'SUBSCRIBER-MAGNET-BYTES');

        $magnet = SubscriberMagnet::create([
            'title' => 'Подарок',
            'file_path' => 'subscriber-magnets/gift.pdf',
            'is_active' => true,
        ]);

        $url = $magnet->publicUrl();
        $this->assertNotNull($url);
        $this->assertStringNotContainsString('/storage/', $url);

        $this->get($url)
            ->assertOk()
            ->assertHeader('content-disposition');
        $this->assertSame('SUBSCRIBER-MAGNET-BYTES', $this->get($url)->streamedContent());
    }

    public function test_unsigned_and_inactive_magnet_downloads_are_closed(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('subscriber-magnets/gift.pdf', 'SUBSCRIBER-MAGNET-BYTES');

        $magnet = SubscriberMagnet::create([
            'title' => 'Подарок',
            'file_path' => 'subscriber-magnets/gift.pdf',
            'is_active' => true,
        ]);

        $this->get(route('subscriber-magnet.file', $magnet))->assertForbidden();

        $magnet->update(['is_active' => false]);
        $signed = URL::signedRoute('subscriber-magnet.file', ['magnet' => $magnet->id]);
        $this->get($signed)->assertNotFound();
    }

    public function test_privatize_command_removes_public_magnet_copies(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('public')->put('magnets/lead.pdf', 'LEAD-MAGNET-BYTES');
        Storage::disk('public')->put('subscriber-magnets/gift.pdf', 'SUBSCRIBER-MAGNET-BYTES');

        $this->artisan('magnets:privatize-files', ['--apply' => true])->assertSuccessful();

        Storage::disk('local')->assertExists('magnets/lead.pdf');
        Storage::disk('local')->assertExists('subscriber-magnets/gift.pdf');
        Storage::disk('public')->assertMissing('magnets/lead.pdf');
        Storage::disk('public')->assertMissing('subscriber-magnets/gift.pdf');
    }
}
