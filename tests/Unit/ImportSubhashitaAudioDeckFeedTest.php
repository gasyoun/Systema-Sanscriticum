<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

final class ImportSubhashitaAudioDeckFeedTest extends TestCase
{
    public function test_dry_run_rejects_malformed_card_collections(): void
    {
        foreach ([
            '{"cards":{"first":{"audio_id":"fixture"}}}',
            '{"cards":{"0":{"audio_id":"fixture"}}}',
            '{"cards":["fixture"]}',
            '{"cards":[["fixture"]]}',
        ] as $json) {
            $this->dryRun($json, 1);
        }
    }

    public function test_dry_run_rejects_missing_or_invalid_recording_identity_and_missing_fallbacks(): void
    {
        foreach ([
            ['verse_deva' => 'धर्मः', 'iast' => 'dharmaḥ'],
            ['audio_id' => 123, 'verse_deva' => 'धर्मः', 'iast' => 'dharmaḥ'],
            ['audio_id' => "\u{00A0}\u{202F}", 'verse_deva' => 'धर्मः', 'iast' => 'dharmaḥ'],
            ['audio_id' => 'fixture', 'iast' => 'dharmaḥ'],
            ['audio_id' => 'fixture', 'verse_deva' => 'धर्मः'],
        ] as $row) {
            $this->dryRun(json_encode(['cards' => [$row]], JSON_THROW_ON_ERROR), 1);
        }
    }

    public function test_dry_run_accepts_current_feed_and_nullable_legacy_fallbacks(): void
    {
        $this->dryRun(json_encode(['cards' => [
            ['audio_id' => 'fixture-1', 'verse_deva' => 'धर्मः', 'is_deva' => null, 'iast' => 'dharmaḥ', 'is_iast' => null, 'is_num' => null],
            ['audio_id' => 'fixture-2', 'is_deva' => 'योगः', 'is_iast' => 'yogaḥ', 'is_num' => 2],
            ['audio_id' => 'fixture-3', 'verse_deva' => '', 'is_deva' => null, 'iast' => '', 'is_iast' => null],
            ['audio_id' => 'fixture-4', 'verse_deva' => null, 'is_deva' => null, 'iast' => null, 'is_iast' => null],
        ]], JSON_THROW_ON_ERROR), 0);
        $this->dryRun('{"cards":[]}', 0);
    }

    private function dryRun(string $json, int $exitCode): void
    {
        config(['features.subhashita_srs' => true]);
        $path = tempnam(sys_get_temp_dir(), 'synthetic-subhashita-');
        $this->assertIsString($path);
        try {
            $this->assertNotFalse(file_put_contents($path, $json));
            $this->artisan('subhashita:import-audio-deck', ['--dry-run' => true, '--path' => $path])
                ->assertExitCode($exitCode);
        } finally {
            @unlink($path);
        }
    }
}
