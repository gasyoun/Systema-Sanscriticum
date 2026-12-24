<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\TranscriptParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class TranscriptParserTimestampShapeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Storage::fake('local');
    }

    public function test_malformed_timestamp_does_not_crash_stored_transcript_parser(): void
    {
        $words = [['word' => 'Пример.', 'start' => ['bad'], 'end' => 3]];
        $path = $this->store($words, 'malformed');
        $this->assertSame([], TranscriptParser::sentencesFromStoredFile($path));
        $this->assertSame([], TranscriptParser::wordsFrom($this->payload($words)));

        foreach ([false, 'not a number', '1e400', INF, NAN, []] as $bad) {
            $this->assertSame([], TranscriptParser::wordsFrom($this->payload([
                ['word' => 'Пример.', 'start' => $bad, 'end' => 3],
            ])));
            $this->assertSame([], TranscriptParser::wordsFrom($this->payload([
                ['word' => 'Пример.', 'start' => 1, 'end' => $bad],
            ])));
        }
    }

    public function test_numeric_timestamps_and_missing_or_null_fallbacks_remain_usable(): void
    {
        $words = [
            ['word' => 'Первое.', 'start' => '66.25', 'end' => '67.5'],
            ['word' => 'Второе.', 'start' => 80, 'end' => null],
            ['word' => 'Третье.', 'start' => null],
            ['word' => 'Четвёртое.', 'start' => 81.125, 'end' => 82.25],
        ];
        $this->assertSame($words, TranscriptParser::wordsFrom($this->payload($words)));
        $sentences = TranscriptParser::sentencesFromStoredFile($this->store($words, 'valid'));
        $this->assertSame(['Первое.', 'Второе.', 'Третье.', 'Четвёртое.'], array_column($sentences, 'text'));
        $this->assertSame([66.25, 80.0, 0.0, 81.125], array_column($sentences, 'start'));
        $this->assertSame([67.5, 80.0, 0.0, 82.25], array_column($sentences, 'end'));
        $this->assertSame(['01:06', '01:20', '00:00', '01:21'], array_column($sentences, 'formatted_time'));
    }

    public function test_legacy_cached_parse_cannot_hide_a_malformed_intermediate_timestamp(): void
    {
        $path = $this->store([
            ['word' => 'Первое', 'start' => 0, 'end' => []],
            ['word' => 'слово.', 'start' => 1, 'end' => 2],
        ], 'legacy-cache');
        $legacy = [[
            'formatted_time' => '00:00',
            'start' => 0.0,
            'end' => 2.0,
            'text' => 'Первое слово.',
            'safe_text' => 'первое слово.',
        ]];
        $key = 'transcript_sentences:v2:local:'.hash('sha256', $path).':'.Storage::disk('local')->lastModified($path);
        Cache::forever($key, $legacy);

        $this->assertSame([], TranscriptParser::sentencesFromStoredFile($path));
        $this->assertSame($legacy, Cache::get($key));
    }

    private function store(array $words, string $suffix): string
    {
        $path = "transcripts/synthetic-timestamps-{$suffix}.json";
        Storage::disk('local')->put($path, json_encode($this->payload($words), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $path;
    }

    private function payload(array $words): array
    {
        return ['results' => ['channels' => [['alternatives' => [['words' => $words]]]]]];
    }
}
