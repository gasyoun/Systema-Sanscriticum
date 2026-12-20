<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Support\TranscriptParser;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TranscriptQuotedSentenceBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_keeps_timestamps_after_closing_quotes_even_if_old_parse_was_cached(): void
    {
        $path = $this->storeWords([
            ['word' => 'стоп', 'punctuated_word' => '«Стоп!»', 'start' => 66.25, 'end' => 67.5],
            ['word' => 'готовы', 'punctuated_word' => '"Готовы?"', 'start' => 70.5, 'end' => 71.9],
            ['word' => 'примечание', 'start' => 80.125, 'end' => 81.75],
        ]);

        Cache::forever('transcript_sentences:local:'.hash('sha256', $path).':'.Storage::disk('local')->lastModified($path), [
            [
                'formatted_time' => '01:06',
                'start' => 66.25,
                'end' => 81.75,
                'text' => '«Стоп!» "Готовы?" примечание',
                'safe_text' => '«стоп!» &quot;готовы?&quot; примечание',
            ],
        ]);

        $landing = LandingPage::create([
            'title' => 'Тестовая стенограмма',
            'slug' => 'transcript-quote-audit',
            'is_active' => true,
            'content' => [[
                'type' => 'webinar_transcript_block',
                'data' => ['transcript_file' => $path],
            ]],
        ]);

        $response = $this->get('/'.$landing->slug)->assertOk();
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $rows = $xpath->query('//button[contains(concat(" ", normalize-space(@class), " "), " transcript-line ")]');
        $displayed = [];
        foreach ($rows as $row) {
            $displayed[] = [$row->getAttribute('data-start'), trim($row->textContent)];
        }

        $this->assertSame([
            ['66.25', '01:06«Стоп!»'],
            ['70.5', '01:10"Готовы?"'],
            ['80.125', '01:20примечание'],
        ], $displayed);
        $sentences = TranscriptParser::sentencesFromStoredFile($path);
        $this->assertSame([67.5, 71.9, 81.75], array_column($sentences, 'end'));
        $this->assertSame([
            '«стоп!»',
            '&quot;готовы?&quot;',
            'примечание',
        ], array_column($sentences, 'safe_text'));
    }

    public function test_a_quote_without_punctuation_and_a_reporting_dash_do_not_split_a_sentence(): void
    {
        $tokens = ['Он', 'сказал', '«да»', 'тихо.', '«Стой!»', '—', 'крикнул', 'он.', 'Потом', 'тишина.'];
        $path = $this->storeWords(array_map(fn ($word, $i) => [
            'punctuated_word' => $word,
            'start' => $i,
            'end' => $i + 1,
        ], $tokens, array_keys($tokens)));

        $sentences = TranscriptParser::sentencesFromStoredFile($path);

        $this->assertSame(['Он сказал «да» тихо.', '«Стой!» — крикнул он.', 'Потом тишина.'], array_column($sentences, 'text'));
        $this->assertSame([0.0, 4.0, 8.0], array_column($sentences, 'start'));
    }

    private function storeWords(array $words): string
    {
        Storage::fake('local');
        $path = 'transcripts/quote-audit.json';
        Storage::disk('local')->put($path, json_encode([
            'results' => ['channels' => [['alternatives' => [['words' => $words]]]]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $path;
    }
}
