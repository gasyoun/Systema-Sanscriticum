<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\LeadResource\Pages\EditLead;
use App\Filament\Resources\LeadResource\RelationManagers\AuditsRelationManager;
use App\Models\Lead;
use App\Models\LeadAudit;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class LeadAuditTimelineActorReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_timeline_eager_loads_only_displayed_actor_data_with_snapshot_and_system_names(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $lead = Lead::withoutEvents(fn (): Lead => Lead::factory()->create());
        $authors = [
            User::factory()->create(['name' => 'Текущее имя А', 'email' => 'history-a@example.invalid']),
            User::factory()->create(['name' => 'Текущее имя Б', 'email' => 'history-b@example.invalid']),
        ];
        $expected = [];
        for ($i = 1; $i <= 10; $i++) {
            $author = $i >= 9 ? null : $authors[$i % 2];
            $name = match ($i) {
                9 => 'Снимок имени бывшего автора',
                10 => 'Система',
                default => 'Снимок имени '.$i,
            };
            $audit = LeadAudit::create([
                'lead_id' => $lead->id,
                'admin_id' => $author?->id,
                'admin_name' => $name,
                'action' => LeadAudit::ACTION_UPDATED,
                'changes' => ['assigned_to' => [null, 42]],
                'created_at' => now()->setDate(2026, 1, 2)->startOfDay()->addMinutes($i),
            ]);
            $expected[$audit->id] = $name.($author ? ' '.$author->email : '');
        }

        $timeline = new AuditsRelationManager;
        $timeline->ownerRecord = $lead;
        $timeline->pageClass = EditLead::class;
        $this->assertTrue(AuditsRelationManager::canViewForRecord($lead, EditLead::class));
        $timeline->mount();
        $timeline->mountInteractsWithTable();
        $timeline->bootedInteractsWithTable();

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $rows = $timeline->getTableRecords();
            $column = $timeline->getTable()->getColumn('admin_name');
            $visibleAuthors = [];
            foreach ($rows as $record) {
                $visibleAuthors[$record->id] = (new Crawler($column->record($record)->render()->render()))->text();
            }
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(array_reverse($expected, true), $visibleAuthors);
        $actorReads = collect($queries)
            ->pluck('query')
            ->map(fn (string $sql): string => strtolower(str_replace(['"', chr(96)], '', $sql)))
            ->filter(fn (string $sql): bool => str_contains($sql, ' from users '));
        $this->assertCount(1, $actorReads);
        $this->assertStringStartsWith('select id, email from users where users.id in ', $actorReads->sole());
    }
}
