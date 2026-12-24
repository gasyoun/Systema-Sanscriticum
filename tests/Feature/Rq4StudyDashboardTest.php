<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Rq4Participant;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * H1005 -- RQ4 admin stats page. Lets a human check enrollment numbers via
 * the web admin panel without SSH to the production server.
 */
class Rq4StudyDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_for_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);

        $this->actingAs($admin)->get('/admin/rq4-study-dashboard')->assertSuccessful();
    }

    public function test_dashboard_denied_for_non_admin(): void
    {
        $student = User::factory()->create(['role' => 'student', 'is_admin' => false]);

        $this->actingAs($student)->get('/admin/rq4-study-dashboard')->assertForbidden();
    }

    public function test_stats_reflect_real_enrollment_and_phase_counts(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);

        Rq4Participant::create([
            'user_id' => User::factory()->create()->id,
            'prior_exposure' => 'kochergina',
            'arm' => 'A',
            'consented_at' => now(),
            'pre_test_completed_at' => now(),
        ]);
        Rq4Participant::create([
            'user_id' => User::factory()->create()->id,
            'prior_exposure' => 'kochergina',
            'arm' => 'B',
            'consented_at' => now(),
        ]);

        $res = $this->actingAs($admin)->get('/admin/rq4-study-dashboard')->assertSuccessful();
        $res->assertSee('Группа A (on-ramp): 1', false);
        $res->assertSee('Группа B (Талмуд): 1', false);
    }

    public function test_dashboard_counts_phase_and_retention_states_in_one_query(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));

        $this->assertSame([
            'Записалось всего 0 Группа A (on-ramp): 0 · Группа B (Талмуд): 0',
            'Прошли 1-й тест 0 —',
            'Прошли 2-й тест 0 —',
            'Прошли тест через 4 недели 0 пока никто не должен',
            'Ожидают напоминания сейчас 0 срок настал, напоминание ещё не отправлено',
        ], $this->dashboardStats());

        $preOnly = ['pre_test_completed_at' => now()->subDays(32)];
        $both = $preOnly + ['post_test_completed_at' => now()->subDays(30)];
        $fixtures = [
            [],
            $preOnly,
            $both + ['retention_due_at' => now()],
            $both + ['retention_due_at' => now()->subDay()],
            $both + ['retention_due_at' => now()->addDay()],
            $both + ['retention_due_at' => now()->subDays(2), 'retention_reminder_sent_at' => now()->subDay()],
            $both + ['retention_due_at' => now()->subDays(3), 'retention_test_completed_at' => now()->subDay()],
            $both,
        ];
        foreach ($fixtures as $i => $attributes) {
            Rq4Participant::create([
                'user_id' => User::factory()->create()->id,
                'prior_exposure' => 'none',
                'arm' => $i % 2 === 0 ? Rq4Participant::ARM_ON_RAMP : Rq4Participant::ARM_TALMUD,
                'consented_at' => now()->subDays(35),
            ] + $attributes);
        }

        $this->assertSame([
            'Записалось всего 8 Группа A (on-ramp): 4 · Группа B (Талмуд): 4',
            'Прошли 1-й тест 7 88% от записавшихся',
            'Прошли 2-й тест 6 86% от прошедших 1-й',
            'Прошли тест через 4 недели 1 1 из 5 ожидаемых',
            'Ожидают напоминания сейчас 2 срок настал, напоминание ещё не отправлено',
        ], $this->dashboardStats());
        Queue::assertNothingPushed();
    }

    public function test_retention_description_keeps_completed_cohort_when_none_are_pending(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->freezeTime();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]));

        foreach ([Rq4Participant::ARM_ON_RAMP, Rq4Participant::ARM_TALMUD] as $arm) {
            Rq4Participant::create([
                'user_id' => User::factory()->create()->id,
                'prior_exposure' => 'none',
                'arm' => $arm,
                'consented_at' => now()->subDays(35),
                'pre_test_completed_at' => now()->subDays(34),
                'post_test_completed_at' => now()->subDays(30),
                'retention_due_at' => now()->subDays(2),
                'retention_test_completed_at' => now()->subDay(),
            ]);
        }
        Rq4Participant::create([
            'user_id' => User::factory()->create()->id,
            'prior_exposure' => 'none',
            'arm' => Rq4Participant::ARM_ON_RAMP,
            'consented_at' => now(),
        ]);

        $this->assertSame([
            'Записалось всего 3 Группа A (on-ramp): 2 · Группа B (Талмуд): 1',
            'Прошли 1-й тест 2 67% от записавшихся',
            'Прошли 2-й тест 2 100% от прошедших 1-й',
            'Прошли тест через 4 недели 2 2 из 2 ожидаемых',
            'Ожидают напоминания сейчас 0 срок настал, напоминание ещё не отправлено',
        ], $this->dashboardStats());
        Queue::assertNothingPushed();
    }

    /** @return list<string> */
    private function dashboardStats(): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->get('/admin/rq4-study-dashboard')->assertOk();
            $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match(
                '/\bfrom\s+["\x60]?rq4_participants\b/i',
                $query['query'],
            ) === 1);
            $this->assertCount(1, $queries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $stats = [];
        foreach ($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-wi-stats-overview-stat ")]') as $stat) {
            $stats[] = $xpath->evaluate('normalize-space(.)', $stat);
        }

        return $stats;
    }
}
