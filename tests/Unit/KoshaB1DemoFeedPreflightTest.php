<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class KoshaB1DemoFeedPreflightTest extends TestCase
{
    public function test_dry_run_rejects_malformed_card_shapes_before_any_import(): void
    {
        $row = $this->row();
        foreach ([
            ['not a card'],
            [['rank' => 1, 'iast' => 'dharma']],
            ['card' => $row],
            (object) [0 => $row],
            (object) [],
            [array_values($row)],
        ] as $cards) {
            $this->assertSame(1, $this->dryRun($cards));
            $this->assertStringContainsString('Invalid or malformed feed', Artisan::output());
            $this->assertStringNotContainsString('would import', Artisan::output());
        }
    }

    public function test_dry_run_keeps_valid_and_empty_lists(): void
    {
        $this->assertSame(0, $this->dryRun([$this->row()]));
        $this->assertStringContainsString('would import 1 deck, 1 card(s)', Artisan::output());
        $this->assertSame(0, $this->dryRun([array_replace($this->row(), ['gloss' => null])]));
        $this->assertSame(0, $this->dryRun([]));
        $this->assertStringContainsString('would import 1 deck, 0 card(s)', Artisan::output());
    }

    private function row(): array
    {
        return [
            'rank' => 1,
            'slp1' => 'Darma',
            'deva' => 'धर्म',
            'iast' => 'dharma',
            'gloss' => 'synthetic gloss',
        ];
    }

    private function dryRun(array|object $cards): int
    {
        config(['features.kosha_srs' => true]);
        $path = tempnam(sys_get_temp_dir(), 'synthetic-kosha-b1-');
        $this->assertIsString($path);
        try {
            file_put_contents($path, json_encode(['id' => 'synthetic-feed', 'cards' => $cards], JSON_THROW_ON_ERROR));

            return Artisan::call('srs:import-kosha-b1-demo', ['--path' => $path, '--dry-run' => true]);
        } finally {
            unlink($path);
        }
    }
}
