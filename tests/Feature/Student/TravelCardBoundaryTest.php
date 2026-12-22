<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class TravelCardBoundaryTest extends TestCase
{
    public function test_card_expires_at_local_midnight_after_the_dst_change(): void
    {
        $user = (new User)->forceFill([
            'timezone' => 'Europe/Moscow',
            'tz_source' => 'device',
            'tz_override' => 'Europe/Berlin',
            'tz_override_until' => '2026-03-29',
        ]);
        $this->actingAs($user);

        $this->travelTo(Carbon::parse('2026-03-29 21:59:59 UTC'));
        $this->view('components.timezone-settings')
            ->assertSee('Временное пребывание: Europe/Berlin до 29.03.2026')
            ->assertDontSee(route('student.timezone.device'))
            ->assertDontSee('Мы определили вашу зону автоматически');

        $this->travelTo(Carbon::parse('2026-03-29 22:00:00 UTC'));
        $this->view('components.timezone-settings')
            ->assertDontSee('Временное пребывание:')
            ->assertSee(route('student.timezone.device'))
            ->assertSee('Мы определили вашу зону автоматически');
        $this->assertSame('Europe/Berlin', $user->tz_override);
    }

    public function test_undated_travel_zone_has_no_empty_end_date(): void
    {
        $this->actingAs((new User)->forceFill(['tz_override' => 'Europe/Berlin']));
        $this->view('components.timezone-settings')->assertSee('Временное пребывание: Europe/Berlin.');
    }

    public function test_manual_timezone_skips_capture_and_automatic_hint(): void
    {
        $this->actingAs((new User)->forceFill(['timezone' => 'Europe/Berlin', 'tz_source' => 'manual']));
        $this->view('components.timezone-settings')
            ->assertDontSee('Мы определили вашу зону автоматически')
            ->assertDontSee(route('student.timezone.device'));
    }

    public function test_initial_capture_does_not_claim_detection_before_it_runs(): void
    {
        $this->actingAs(new User);
        $this->view('components.timezone-settings')
            ->assertSee(route('student.timezone.device'))
            ->assertDontSee('Мы определили вашу зону автоматически');
    }
}
