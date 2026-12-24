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
use Tests\TestCase;

final class MarathonConsultationQuestionsReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_loads_only_the_lead_fields_it_displays(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        foreach ([['Учебный участник А', 'fixture-a@example.test', 'Учебный вопрос А'], ['Учебный участник Б', 'fixture-b@example.test', 'Учебный вопрос Б'], ['Учебный участник без вопроса', 'fixture-c@example.test', null]] as [$name, $contact, $question]) {
            $lead = Lead::withoutEvents(fn () => Lead::factory()->create(['name' => $name, 'contact' => $contact]));
            MarathonEnrollment::withoutEvents(fn () => MarathonEnrollment::create([
                'lead_id' => $lead->id,
                'track' => MarathonEnrollment::TRACK_FREE,
                'day0_started_at' => now()->subDays(2),
                'day2_question' => $question,
            ]));
        }
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        DB::enableQueryLog();
        $response = $this->get('/admin/marathon-consultation-questions')->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($sql) => strtolower(str_replace(['"', chr(96)], '', $sql)));
        DB::disableQueryLog();
        $response->assertSee('Учебный вопрос А')->assertSee('Учебный вопрос Б')
            ->assertSee('Учебный участник А')->assertSee('fixture-a@example.test')
            ->assertDontSee('Учебный участник без вопроса');
        $this->assertTrue($queries->contains(fn ($sql) => str_starts_with($sql, 'select id, name, contact from leads')));
        Queue::assertNothingPushed();
    }
}
