<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Filament\Pages\VisitorsOnline;
use App\Models\SupportVisitorPresence;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class VisitorsOnlineReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_online_list_reads_only_display_inputs_and_keeps_scope_order_and_status(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 2)->setTime(13, 0));
        config()->set([
            'features.support_visitor_presence' => true,
            'support_presence.online_window_seconds' => 75,
            'support_presence.proactive.hot_paths' => ['/fixture-hot'],
            'support_hours.enabled' => false,
        ]);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $admin = User::factory()->create(['role' => Roles::ADMIN]);
        $student = User::factory()->create(['name' => 'Посетитель теста']);

        $base = [
            'current_url' => 'https://fixture.invalid/fixture-cold',
            'visitor_ip' => '192.0.2.42',
            'visitor_region' => 'Синтетический регион',
            'referrer' => 'https://fixture.invalid/?q='.str_repeat('y', 1024),
            'first_seen_at' => now()->subMinutes(3),
            'last_seen_at' => now()->subSeconds(15),
        ];
        for ($i = 1; $i <= 30; $i++) {
            SupportVisitorPresence::create($base + ['guest_token' => 'fixture-guest-'.$i]);
        }
        SupportVisitorPresence::create(array_replace($base, [
            'guest_token' => 'fixture-student',
            'user_id' => $student->id,
            'visitor_city' => 'Город теста',
            'visitor_country' => 'XX',
            'current_url' => 'https://fixture.invalid/fixture-hot/lesson',
            'last_seen_at' => now()->subSeconds(1),
        ]));
        SupportVisitorPresence::create(array_replace($base, [
            'guest_token' => 'fixture-expired',
            'current_url' => 'https://fixture.invalid/fixture-expired',
            'last_seen_at' => now()->subSeconds(76),
        ]));

        $this->actingAs($admin);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(VisitorsOnline::getUrl(panel: 'admin'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $rows = (new Crawler($response->getContent()))->filter('.fi-visitors-online tbody tr');
        $this->assertCount(31, $rows);
        $this->assertStringContainsString('Посетитель теста студент', $rows->eq(0)->text());
        $this->assertStringContainsString('Город теста, XX', $rows->eq(0)->text());
        $this->assertSame('https://fixture.invalid/fixture-hot/lesson', $rows->eq(0)->filter('td:nth-child(3) span')->attr('title'));
        $this->assertSame('2 мин', $rows->eq(0)->filter('td:nth-child(4)')->text());
        $this->assertStringContainsString('Написать', $rows->eq(0)->text());
        $this->assertStringContainsString('Гость', $rows->eq(1)->text());
        $this->assertStringContainsString('Посетитель не на горячей странице', $rows->eq(1)->text());
        $response->assertDontSee('fixture-expired')->assertDontSee($base['referrer']);

        $reads = collect($queries)
            ->pluck('query')
            ->map(fn (string $sql): string => strtolower(str_replace(['"', chr(96)], '', $sql)))
            ->filter(fn (string $sql): bool => str_contains($sql, ' from support_visitor_presences'))
            ->values();

        $this->assertCount(1, $reads);
        $this->assertStringStartsWith(
            'select id, user_id, visitor_city, visitor_country, current_url, first_seen_at, last_seen_at from support_visitor_presences ',
            $reads->sole(),
        );
    }
}
