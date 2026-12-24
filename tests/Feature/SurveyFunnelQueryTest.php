<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SurveyEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class SurveyFunnelQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_funnel_counts_sent_and_completed_without_an_extra_read(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        // Simulate the usual already-throttled activity middleware for the synthetic manager.
        Redis::shouldReceive('set')->andReturn(false);
        $this->travelTo(now()->setDate(2026, 12, 23)->setTime(12, 0));
        config([
            'surveys.definitions.synthetic-query' => ['title' => 'Синтетическая воронка'],
            'surveys.definitions.synthetic-empty' => ['title' => 'Пустая воронка'],
        ]);
        $manager = User::factory()->create(['role' => 'manager']);

        $today = now();
        $boundary = now()->subDays(14)->startOfDay();
        $old = now()->subDays(15)->startOfDay();
        $a = '11111111-1111-1111-1111-111111111111';
        $b = '22222222-2222-2222-2222-222222222222';

        $add = static function (string $event, ?string $session, $date, ?int $page = null, string $wave = 'synthetic-query'): void {
            DB::table('survey_events')->insert([
                'survey_slug' => $wave,
                'event' => $event,
                'session_key' => $session,
                'page_index' => $page,
                'created_at' => $date,
                'updated_at' => $date,
            ]);
        };

        // Invitation and completion events count rows, not distinct sessions.
        $add(SurveyEvent::SENT, $a, $today);
        $add(SurveyEvent::SENT, $a, $today);
        $add(SurveyEvent::SENT, null, $old);
        $add(SurveyEvent::COMPLETED, $a, $today);
        $add(SurveyEvent::COMPLETED, $a, $today);
        $add(SurveyEvent::COMPLETED, null, $boundary);

        // Opened/started count distinct non-null sessions, at any timestamp.
        $add(SurveyEvent::OPENED, $a, $today);
        $add(SurveyEvent::OPENED, $a, $today);
        $add(SurveyEvent::OPENED, $b, $old);
        $add(SurveyEvent::OPENED, null, $today);
        $add(SurveyEvent::STARTED, $a, $today);
        $add(SurveyEvent::STARTED, $a, $today);
        $add(SurveyEvent::STARTED, null, $today);

        $add(SurveyEvent::PAGE, $a, $today, 1);
        $add(SurveyEvent::PAGE, $a, $today, 1);
        $add(SurveyEvent::PAGE, $b, $old, 1);
        $add(SurveyEvent::PAGE, null, $today, 1);
        $add(SurveyEvent::PAGE, $b, $today, 2);
        $add('other', $a, $today);
        $add(SurveyEvent::SENT, null, $today, wave: 'different-wave');
        $add(SurveyEvent::COMPLETED, null, $today, wave: 'different-wave');

        DB::table('survey_invitations')->insert([
            'survey_slug' => 'synthetic-query',
            'user_id' => $manager->id,
            'channel' => 'telegram',
            'status' => 'queued',
            'created_at' => $today,
            'updated_at' => $today,
        ]);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->actingAs($manager)->get('/admin/surveys/synthetic-query')
            ->assertOk()
            ->assertSee('Синтетическая воронка')
            ->assertSee('Приглашений ушло')
            ->assertSee('Начали (сессии)')
            ->assertSee('100%')
            ->assertSee('Страница 1')
            ->assertSee('Страница 2')
            ->assertSee('09.12')
            ->assertSee('23.12')
            ->assertDontSee($a)
            ->assertDontSee($b);

        $response->assertViewHas('counts', [
            'sent' => 3,
            'opened' => 2,
            'started' => 1,
            'completed' => 3,
        ]);
        $this->assertSame([1 => 2, 2 => 1], $response->viewData('pageCounts')->all());
        $this->assertSame(['queued' => 1], $response->viewData('invitationCounts')->all());
        $daily = $response->viewData('daily');
        $this->assertSame(['2026-12-09', '2026-12-23'], $daily->keys()->all());
        $this->assertSame(1, (int) $daily['2026-12-09'][SurveyEvent::COMPLETED]);
        $this->assertSame(1, (int) $daily['2026-12-23'][SurveyEvent::SENT]);
        $this->assertSame(2, (int) $daily['2026-12-23'][SurveyEvent::STARTED]);
        $this->assertSame(2, (int) $daily['2026-12-23'][SurveyEvent::OPENED]);
        // The daily metric remains distinct across pages, including its legacy null fallback.
        $this->assertSame(3, (int) $daily['2026-12-23'][SurveyEvent::PAGE]);
        $populatedQueries = DB::getQueryLog();

        DB::flushQueryLog();
        $empty = $this->get('/admin/surveys/synthetic-empty')
            ->assertOk()
            ->assertSee('Пустая воронка')
            ->assertSee('Пока нет переходов по страницам')
            ->assertSee('Событий за последние 14 дней нет.');
        $empty->assertViewHas('counts', [
            'sent' => 0,
            'opened' => 0,
            'started' => 0,
            'completed' => 0,
        ]);
        $this->assertTrue($empty->viewData('pageCounts')->isEmpty());
        $this->assertTrue($empty->viewData('invitationCounts')->isEmpty());
        $this->assertTrue($empty->viewData('daily')->isEmpty());
        $emptyQueries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach (array_merge($populatedQueries, $emptyQueries) as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $query['query']);
        }

        foreach ([$populatedQueries, $emptyQueries] as $queries) {
            $eventReads = collect($queries)->filter(fn (array $query): bool => str_contains($query['query'], 'survey_events'));
            $this->assertCount(4, $eventReads);
        }
    }
}
