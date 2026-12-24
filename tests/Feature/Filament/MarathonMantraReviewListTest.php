<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Lead;
use App\Models\MarathonEnrollment;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MarathonMantraReviewListTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_queue_loads_only_displayed_lead_fields(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::shouldReceive('disk')->never();
        foreach ([
            ['Учебный участник проверки', 'fixture-review@example.test', MarathonEnrollment::TRACK_PAID, now()],
            ['Учебный участник без записи', 'fixture-no-voice@example.test', MarathonEnrollment::TRACK_PAID, null],
            ['Учебный участник самостоятельной проверки', 'fixture-free@example.test', MarathonEnrollment::TRACK_FREE, now()],
        ] as [$name, $contact, $track, $receivedAt]) {
            $lead = Lead::withoutEvents(fn () => Lead::factory()->create(['name' => $name, 'contact' => $contact]));
            MarathonEnrollment::withoutEvents(fn () => MarathonEnrollment::create([
                'lead_id' => $lead->id,
                'cohort' => MarathonEnrollment::COHORT_DEVA,
                'track' => $track,
                'day0_started_at' => now()->subDays(2),
                'day2_voice_received_at' => $receivedAt,
                'day2_voice_curator_note' => 'Учебная заметка',
            ]));
        }
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        DB::enableQueryLog();
        try {
            $response = $this->get('/admin/marathon-mantra-reviews')->assertOk();
            $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($sql) => strtolower(str_replace(['"', chr(96)], '', $sql)));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $response->assertSeeText('Учебный участник проверки')
            ->assertSeeText('fixture-review@example.test')
            ->assertSeeText('Учебная заметка')
            ->assertDontSeeText('Учебный участник без записи')
            ->assertDontSeeText('Учебный участник самостоятельной проверки');
        $this->assertTrue($queries->contains(fn ($sql) => str_starts_with($sql, 'select id, name, contact from leads')));
        $this->assertFalse($queries->contains(fn ($sql) => str_starts_with($sql, 'select * from leads')));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
