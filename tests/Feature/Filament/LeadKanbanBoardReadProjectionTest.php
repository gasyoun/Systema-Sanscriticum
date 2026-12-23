<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\LeadKanbanBoard;
use App\Models\Lead;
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

class LeadKanbanBoardReadProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_board_loads_only_card_data_and_preserves_groups_labels_order_and_pulse(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $this->travelTo(now()->setDate(2026, 1, 5)->setTime(12, 0));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::MANAGER]));

        $attributes = [
            'name' => '',
            'contact' => '',
            'email' => null,
            'status' => 'new',
            'user_agent' => str_repeat('synthetic-agent ', 100),
        ];
        for ($i = 1; $i <= 20; $i++) {
            $this->lead($attributes, 4 + $i, [
                'name' => 'Строка другой стадии '.$i,
                'status' => 'in_work',
            ]);
        }
        $noName = $this->lead($attributes, 4);
        $mail = $this->lead($attributes, 3, ['email' => 'fixture@example.invalid']);
        $contact = $this->lead($attributes, 2, ['contact' => 'Контакт фикстуры']);
        $name = $this->lead($attributes, 1, [
            'name' => 'Имя фикстуры',
            'contact' => 'Не выбранный контакт',
            'email' => 'other-fixture@example.invalid',
            'updated_at' => now()->subSecond(),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(LeadKanbanBoard::getUrl(panel: 'admin'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $board = new Crawler($response->getContent());
        $cards = $board->filter('[data-status-id="new"] .record');
        $this->assertSame(
            array_map(fn (Lead $lead): string => (string) $lead->id, [$name, $contact, $mail, $noName]),
            $cards->each(fn (Crawler $card): ?string => $card->attr('id')),
        );
        $this->assertSame(
            ['Имя фикстуры', 'Контакт фикстуры', 'fixture@example.invalid', 'Лид #'.$noName->id],
            $cards->each(fn (Crawler $card): string => $card->text()),
        );
        $this->assertCount(20, $board->filter('[data-status-id="in_work"] .record'));
        $this->assertStringContainsString('animate-pulse-twice', $cards->eq(0)->attr('x-init'));
        $this->assertNull($cards->eq(1)->attr('x-init'));

        $reads = collect($queries)
            ->pluck('query')
            ->map(fn (string $sql): string => strtolower(str_replace(['"', chr(96)], '', $sql)))
            ->filter(fn (string $sql): bool => str_contains($sql, ' from leads order by created_at desc'))
            ->values();
        $this->assertCount(1, $reads);
        $this->assertSame('select id, status, name, contact, email, updated_at from leads order by created_at desc', $reads->sole());
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $extra
     */
    private function lead(array $base, int $minutesAgo, array $extra = []): Lead
    {
        return Lead::withoutEvents(fn (): Lead => Lead::factory()->create(array_replace($base, [
            'created_at' => now()->subMinutes($minutesAgo),
            'updated_at' => now()->subMinutes($minutesAgo),
        ], $extra)));
    }
}
