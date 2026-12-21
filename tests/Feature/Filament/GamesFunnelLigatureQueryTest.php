<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\GamesFunnel;
use App\Models\GameEvent;
use App\Models\User;
use App\Support\Roles;
use DateTimeInterface;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GamesFunnelLigatureQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_ligature_table_reads_only_ligature_item_result_payloads(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2030-02-15 12:00:00', 'Europe/Moscow'));
        $recent = now()->subMinutes(5);

        for ($i = 1; $i <= 24; $i++) {
            $this->event($i % 2 ? 'roots' : 'match', 'top-10', 'fixture-other-'.$i, 9000, 3, $recent);
        }
        $this->event('ligatures', 'top-10', 'jña', 1000, 0, $recent);
        $this->event('ligatures', 'top-10', 'jña', 3000, 2, $recent);
        $this->event('ligatures', 'twins', 'kṣa', 1100, 1, $recent);
        $this->event('ligatures', 'twins', 'tra', 1100, 1, $recent);
        $this->event('ligatures', 'top-10', 'fixture-old', 9999, 3, now()->subDays(15));
        $this->event('ligatures', 'top-10', 'fixture-other-event', 9999, 3, $recent, GameEvent::COMPLETE);

        $this->event('LIGATURES', 'top-10', 'fixture-legacy-case', 9999, 3, $recent);

        $loadedDrills = [];
        Event::listen('eloquent.retrieved: '.GameEvent::class, static function (GameEvent $row) use (&$loadedDrills): void {
            if (array_key_exists('payload', $row->getAttributes())) {
                $loadedDrills[] = $row->drill;
            }
        });

        $response = $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]))
            ->get(GamesFunnel::getUrl())
            ->assertOk()
            ->assertSeeText('roots')
            ->assertSeeText('match')
            ->assertDontSeeText('fixture-legacy-case');
        $this->assertCount(4, array_filter($loadedDrills, static fn (string $drill): bool => $drill === 'ligatures'));
        // A case-insensitive SQL collation can prefetch the uppercase row; the
        // existing strict PHP filter must still omit it from the table.
        $this->assertSame([], array_values(array_diff($loadedDrills, ['ligatures', 'LIGATURES'])));

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $rendered = [];
        foreach ($xpath->query('//table[thead//th[normalize-space(.) = "Чтение (IAST)"]]/tbody/tr') as $row) {
            $rendered[] = array_map(fn ($cell) => $xpath->evaluate('normalize-space(.)', $cell), iterator_to_array($xpath->query('./td', $row)));
        }
        $tied = array_slice($rendered, 0, 2);
        sort($tied);
        $this->assertSame([
            ['twins', 'kṣa', '1', '1,100', '100%'],
            ['twins', 'tra', '1', '1,100', '100%'],
            ['top-10', 'jña', '2', '2,000', '50%'],
        ], [...$tied, ...array_slice($rendered, 2)]);

        $this->assertCount(28, GameEvent::difficulty(now()->subDays(14)));
    }

    private function event(
        string $drill,
        string $band,
        string $item,
        int $ms,
        int $wrong,
        DateTimeInterface $at,
        string $event = GameEvent::ITEM_RESULT,
    ): void {
        GameEvent::query()->create([
            'drill' => $drill,
            'band' => $band,
            'event' => $event,
            'payload' => ['items' => [['r' => $item, 'ms' => $ms, 'wrong' => $wrong]]],
            'created_at' => $at,
            'authenticated' => false,
        ]);
    }
}
