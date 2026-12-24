<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\MarathonQuizProgress;
use App\Models\Lead;
use App\Models\MarathonEnrollment;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MarathonQuizProgressReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_loads_only_rendered_lead_fields(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $lead = Lead::factory()->create([
            'name' => 'Fixture quiz participant',
            'contact' => 'fixture@example.test',
            'magnet_token' => 'dummy-fixture',
        ]);
        MarathonEnrollment::create([
            'lead_id' => $lead->id, 'track' => MarathonEnrollment::TRACK_FREE,
            'day0_started_at' => now(), 'day1_engaged_at' => now(),
            'day1_quiz_seconds' => 65,
        ]);
        $loaded = [];
        Lead::retrieved(static function (Lead $row) use ($lead, &$loaded): void {
            if ($row->id === $lead->id) {
                $loaded[] = array_keys($row->getAttributes());
            }
        });
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]))
            ->get(MarathonQuizProgress::getUrl())->assertOk()
            ->assertSee($lead->name)->assertSee($lead->contact)->assertSee('1 мин 5 сек');
        $this->assertContains(['id', 'name', 'contact', 'magnet_token'], $loaded);
        foreach ($loaded as $fields) {
            $this->assertEmpty(array_diff($fields, ['id', 'name', 'contact', 'magnet_token']));
        }
        Queue::assertNothingPushed();
    }
}
