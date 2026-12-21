<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class DeviceTimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.cabinet_hybrid' => false]);
    }

    public function test_matching_device_does_not_demote_a_manual_home_zone_during_travel(): void
    {
        $user = User::factory()->create([
            'timezone' => 'Europe/Moscow', 'tz_source' => 'manual', 'tz_override' => 'Europe/Berlin',
        ]);
        $this->actingAs($user);
        foreach (['Europe/Moscow', 'Asia/Kolkata'] as $zone) {
            $this->postJson(route('student.timezone.device'), ['timezone' => $zone])->assertOk()->assertJsonPath('kept', 'manual');
            $this->assertSame('manual', $user->refresh()->tz_source);
            $this->assertSame('Europe/Moscow', $user->timezone);
        }
    }

    public function test_device_updates_resume_after_the_last_local_travel_day(): void
    {
        $this->travelTo(Carbon::parse('2026-03-29 21:59:59 UTC'));
        $user = User::factory()->create([
            'timezone' => 'Europe/Moscow', 'tz_source' => 'device',
            'tz_override' => 'Europe/Berlin', 'tz_override_until' => '2026-03-29',
        ]);
        $this->actingAs($user);
        $url = route('student.timezone.device');
        $this->postJson($url, ['timezone' => 'Asia/Kolkata'])->assertOk()->assertJsonPath('kept', 'travel');
        $this->assertSame('Europe/Moscow', $user->refresh()->timezone);
        $this->assertSame('Europe/Berlin', $user->effectiveTimezone());

        $this->travelTo(Carbon::parse('2026-03-29 22:00:00 UTC'));
        $this->assertSame('Europe/Moscow', $user->effectiveTimezone());
        $this->postJson($url, ['timezone' => 'Asia/Kolkata'])->assertOk()->assertJsonMissingPath('kept');
        $this->assertSame('Asia/Kolkata', $user->refresh()->timezone);
    }
}
