<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Lesson;
use App\Services\HindiAttachmentDrills;
use App\Services\HindiTranscriptDrillExtractor;
use App\Services\HindiTranscriptDrills;
use App\Support\TranscriptParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * H2443 — fixture transcript → deterministic cloze / translate / vocab pick.
 */
class HindiTranscriptDrillExtractorTest extends TestCase
{
    public function test_fixture_yields_translate_cloze_and_vocab_pick(): void
    {
        $sentences = $this->fixtureSentences();
        $items = (new HindiTranscriptDrillExtractor)->extract($sentences);

        $types = array_column($items, 'type');
        $this->assertContains(HindiTranscriptDrillExtractor::TYPE_TRANSLATE, $types);
        $this->assertContains(HindiTranscriptDrillExtractor::TYPE_CLOZE, $types);
        $this->assertContains(HindiTranscriptDrillExtractor::TYPE_VOCAB_PICK, $types);

        $kitab = $this->firstOfType($items, HindiTranscriptDrillExtractor::TYPE_TRANSLATE);
        $this->assertSame('kitāb', $this->hindiOf($kitab));
        $this->assertSame('книга', $kitab['answer']);
        $this->assertSame('Как по-русски: kitāb', $kitab['prompt']);

        $namaste = collect($items)->first(
            fn (array $i): bool => $i['type'] === HindiTranscriptDrillExtractor::TYPE_TRANSLATE
                && str_contains($i['prompt'], 'नमस्ते'),
        );
        $this->assertNotNull($namaste);
        $this->assertSame('здравствуйте', $namaste['answer']);

        $pani = collect($items)->first(
            fn (array $i): bool => $i['type'] === HindiTranscriptDrillExtractor::TYPE_CLOZE
                && $i['answer'] === 'पानी',
        );
        $this->assertNotNull($pani);
        $this->assertStringContainsString('_____', $pani['prompt']);
        $this->assertStringContainsString('Повторите слово', $pani['prompt']);

        $kaise = collect($items)->first(
            fn (array $i): bool => $i['type'] === HindiTranscriptDrillExtractor::TYPE_CLOZE
                && $i['answer'] === 'kaise',
        );
        $this->assertNotNull($kaise);

        $pick = $this->firstOfType($items, HindiTranscriptDrillExtractor::TYPE_VOCAB_PICK);
        $this->assertIsArray($pick['choices']);
        $this->assertContains($pick['answer'], $pick['choices']);
        $this->assertCount(3, $pick['choices']);

        $again = (new HindiTranscriptDrillExtractor)->extract($sentences);
        $this->assertSame(array_column($items, 'id'), array_column($again, 'id'));
        $this->assertSame(array_column($items, 'answer'), array_column($again, 'answer'));
    }

    #[DataProvider('unicodeBoundaryCases')]
    public function test_extraction_preserves_complete_unicode_characters(string $input, string $prompt, string $answer): void
    {
        $items = (new HindiTranscriptDrillExtractor)->extract([['text' => $input, 'start' => 0]]);
        $this->assertCount(1, $items);
        $this->assertSame($prompt, $items[0]['prompt']);
        $this->assertSame($answer, $items[0]['answer']);
        $this->assertTrue(mb_check_encoding($items[0]['prompt'], 'UTF-8'));
        $this->assertTrue(mb_check_encoding($items[0]['answer'], 'UTF-8'));
        $this->assertIsString(json_encode($items, JSON_THROW_ON_ERROR));
    }

    public static function unicodeBoundaryCases(): array
    {
        return [
            'Latin Hindi ending in long i' => ['«pānī» — это вода', 'Как по-русски: pānī', 'вода'],
            'Russian gloss ending in r' => ['«kitāb» — это мир', 'Как по-русски: kitāb', 'мир'],
            'Devanagari ending in pha' => ['Повторите слово साफ.', 'Повторите слово _____.', 'साफ'],
            'normal punctuation remains trimmed' => ['«kitāb» — это книга!', 'Как по-русски: kitāb', 'книга'],
        ];
    }

    public function test_decomposed_latin_cloze_keeps_original_word_and_prompt(): void
    {
        $extractor = new HindiTranscriptDrillExtractor;
        foreach (['pānī', "pa\u{0304}ni\u{0304}"] as $word) {
            $sentence = 'Повторите слово '.$word.'.';
            $items = $extractor->extract([['text' => $sentence, 'start' => 3.0]]);
            $this->assertCount(1, $items);
            $this->assertSame(HindiTranscriptDrillExtractor::TYPE_CLOZE, $items[0]['type']);
            $this->assertSame('Повторите слово _____.', $items[0]['prompt']);
            $this->assertSame($sentence, $items[0]['sentence']);
            $this->assertSame($word, $items[0]['answer']);
            $this->assertTrue(HindiTranscriptDrillExtractor::answersMatch($word, 'pānī'));
        }
    }

    public function test_canonical_duplicate_clozes_do_not_create_duplicate_correct_choices(): void
    {
        $decomposed = "pa\u{0304}ni\u{0304}";
        foreach ([['pānī', $decomposed], [$decomposed, 'pānī']] as $spellings) {
            $words = [...$spellings, 'kitāb', 'namaste'];
            $items = (new HindiTranscriptDrillExtractor)->extract(array_map(
                fn (string $word): array => ['text' => 'Повторите '.$word.'.'],
                $words
            ));
            $this->assertSame($words, array_column(array_slice($items, 0, 4), 'answer'));
            $pick = $this->firstOfType($items, HindiTranscriptDrillExtractor::TYPE_VOCAB_PICK);
            $this->assertCount(3, $pick['choices']);
            $this->assertSame(1, count(array_filter($pick['choices'], fn (string $word): bool => HindiTranscriptDrillExtractor::answersMatch('pānī', $word))));
            $this->assertContains($spellings[0], $pick['choices']);
            $this->assertContains('kitāb', $pick['choices']);
            $this->assertContains('namaste', $pick['choices']);
        }
    }

    public function test_current_cache_epochs_do_not_reuse_pre_normalization_empty_items(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['cache.default' => 'array']);
        $transcript = 'transcripts/synthetic-decomposed-cloze.json';
        $attachment = 'lesson_materials/synthetic-decomposed-cloze.txt';
        $word = "pa\u{0304}ni\u{0304}";
        $tokens = ['Повторите', 'слово', $word.'.'];
        $words = array_map(fn (string $text, int $i): array => [
            'punctuated_word' => $text,
            'start' => $i,
            'end' => $i + 1,
        ], $tokens, array_keys($tokens));
        Storage::disk('public')->put($transcript, json_encode([
            'results' => ['channels' => [['alternatives' => [['words' => $words]]]]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        Storage::disk('public')->put($attachment, implode(' ', $tokens));
        $lesson = (new Lesson)->forceFill(['id' => 987654, 'transcript_file' => $transcript, 'attachments' => [$attachment]]);
        $oldTranscriptKey = 'hindi_transcript_drills:v7:'.hash('sha256', $transcript).':'.Storage::disk('public')->lastModified($transcript);
        $attachmentMtime = Storage::disk('public')->lastModified($attachment);
        $oldAttachmentKey = 'hindi_attachment_drills:v3:'.$lesson->id.':'.hash('sha256', $attachment.':'.$attachmentMtime.':'.$attachmentMtime);
        Cache::forever($oldTranscriptKey, ['source' => '', 'items' => []]);
        Cache::forever($oldAttachmentKey, []);

        $transcriptItems = app(HindiTranscriptDrills::class)->itemsFor($lesson);
        $attachmentItems = app(HindiAttachmentDrills::class)->itemsFor($lesson);
        $this->assertSame([$word], array_column($transcriptItems, 'answer'));
        $this->assertSame([$word], array_column($attachmentItems, 'answer'));
        $this->assertSame('attachment', $attachmentItems[0]['source']);
        $this->assertSame(['source' => '', 'items' => []], Cache::get($oldTranscriptKey));
        $this->assertSame([], Cache::get($oldAttachmentKey));
    }

    public function test_both_drill_services_regenerate_instead_of_using_old_cached_items(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['cache.default' => 'array']);
        $transcript = 'transcripts/synthetic-unicode-boundary.json';
        $attachment = 'lesson_materials/synthetic-unicode-boundary.txt';
        $tokens = ['«pānī»', '—', 'это', 'вода.'];
        $words = array_map(fn (string $text, int $i): array => [
            'punctuated_word' => $text,
            'start' => $i,
            'end' => $i + 1,
        ], $tokens, array_keys($tokens));
        Storage::disk('public')->put($transcript, json_encode([
            'results' => ['channels' => [['alternatives' => [['words' => $words]]]]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        Storage::disk('public')->put($attachment, '«kitāb» — это мир');
        $lesson = (new Lesson)->forceFill(['id' => 987654, 'transcript_file' => $transcript, 'attachments' => [$attachment]]);
        $oldTranscriptKey = 'hindi_transcript_drills:v6:'.hash('sha256', $transcript).':'.Storage::disk('public')->lastModified($transcript);
        $attachmentMtime = Storage::disk('public')->lastModified($attachment);
        $oldAttachmentKey = 'hindi_attachment_drills:v1:'.$lesson->id.':'.hash('sha256', $attachment.':'.$attachmentMtime.':'.$attachmentMtime);
        $stale = [['prompt' => 'stale synthetic cache']];
        Cache::forever($oldTranscriptKey, ['source' => '', 'items' => $stale]);
        Cache::forever($oldAttachmentKey, $stale);

        $transcriptItems = app(HindiTranscriptDrills::class)->itemsFor($lesson);
        $attachmentItems = app(HindiAttachmentDrills::class)->itemsFor($lesson);
        $this->assertSame(['Как по-русски: pānī', 'Как по-русски: kitāb'], [$transcriptItems[0]['prompt'], $attachmentItems[0]['prompt']]);
        $this->assertSame(['вода', 'мир'], [$transcriptItems[0]['answer'], $attachmentItems[0]['answer']]);
        $this->assertSame('attachment', $attachmentItems[0]['source']);
        $this->assertSame(['source' => '', 'items' => $stale], Cache::get($oldTranscriptKey));
        $this->assertSame($stale, Cache::get($oldAttachmentKey));
    }

    public function test_russian_only_sentence_is_skipped(): void
    {
        $items = (new HindiTranscriptDrillExtractor)->extract([
            ['text' => 'Сегодня мы повторяем прошедшие формы.', 'start' => 1.0],
        ]);

        $this->assertSame([], $items);
    }

    public function test_answer_match_is_case_and_punctuation_insensitive(): void
    {
        $this->assertTrue(HindiTranscriptDrillExtractor::answersMatch('книга', 'Книга!'));
        $this->assertTrue(HindiTranscriptDrillExtractor::answersMatch('здравствуйте', 'Здравствуйте'));
        $this->assertFalse(HindiTranscriptDrillExtractor::answersMatch('книга', 'тетрадь'));
    }

    public function test_answer_match_preserves_meaningful_hindi_marks(): void
    {
        foreach ([['काल', 'कल'], ['पानी', 'पान'], ['कर्म', 'करम'], ['हैं', 'है'], ['किताब', 'कतब']] as [$expected, $wrong]) {
            $this->assertFalse(HindiTranscriptDrillExtractor::answersMatch($expected, $wrong));
        }
        foreach ([['क़लम', 'क़लम'], ['kitāb', "kita\u{0304}b"], ['पानी', 'पानी।'], ['ёлка', 'ЕЛКА!']] as [$expected, $correct]) {
            $this->assertTrue(HindiTranscriptDrillExtractor::answersMatch($expected, $correct));
        }
    }

    /**
     * @return list<array{formatted_time:string,start:float,end:float,text:string,safe_text:string}>
     */
    private function fixtureSentences(): array
    {
        $path = dirname(__DIR__).'/fixtures/hindi_transcript/hindi_lesson_sample.json';
        $payload = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($payload);

        $words = TranscriptParser::wordsFrom($payload);
        $this->assertNotSame([], $words);

        $sentences = [];
        $current = '';
        $start = 0.0;
        $end = 0.0;
        foreach ($words as $wordData) {
            if ($current === '') {
                $start = (float) ($wordData['start'] ?? 0);
            }
            $word = (string) ($wordData['punctuated_word'] ?? $wordData['word'] ?? '');
            $current .= $word.' ';
            $end = (float) ($wordData['end'] ?? $start);
            if (preg_match('/[.!?]$/', trim($word))) {
                $text = trim($current);
                $sentences[] = [
                    'formatted_time' => '00:00',
                    'start' => $start,
                    'end' => $end,
                    'text' => $text,
                    'safe_text' => mb_strtolower($text),
                ];
                $current = '';
            }
        }

        return $sentences;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function firstOfType(array $items, string $type): array
    {
        foreach ($items as $item) {
            if ($item['type'] === $type) {
                return $item;
            }
        }
        $this->fail('missing type '.$type);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function hindiOf(array $item): string
    {
        $this->assertIsString($item['prompt']);
        $this->assertMatchesRegularExpression('/Как по-русски: (.+)$/u', $item['prompt']);
        preg_match('/Как по-русски: (.+)$/u', $item['prompt'], $m);

        return $m[1];
    }
}
