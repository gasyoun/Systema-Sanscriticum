<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Разбор JSON-расшифровки (формат Deepgram) в массив предложений с таймкодами.
 *
 * Источник — Lesson::$transcript_file. H3308: стенограммы платных уроков больше не
 * лежат на публичном диске (/storage статически раздаёт их без всякой авторизации),
 * поэтому читаем с диска `local`; для строк, ещё не перенесённых командой
 * lessons:privatize-gated-assets, остаётся fallback на `public`.
 * Берём именно слова (results.channels[0].alternatives[0].words[]) — они на 100% полные —
 * и склеиваем в предложения, закрывая по .!? и сохраняя «хвост» без завершающего знака.
 *
 * Используется и в плеере урока (StudentController), и в блоке лендинга
 * «Стенограмма вебинара» (promo.blocks.webinar_transcript_block).
 */
final class TranscriptParser
{
    /**
     * @return list<array{formatted_time:string,start:float,end:float,text:string,safe_text:string}>
     */
    public static function sentencesFromStoredFile(?string $path): array
    {
        // Lesson uploads and the transcript ingest both store files under transcripts/.
        // A stored path outside that directory is not a lecture transcript.
        if (! self::isStoredTranscriptPath($path)) {
            return [];
        }

        $path = str_replace('\\', '/', trim((string) $path));

        // H3308: приватный диск — основное хранилище; `public` — легаси до прогона
        // lessons:privatize-gated-assets на проде.
        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return self::parseFromDisk($disk, $path);
            }
        }

        return [];
    }

    /**
     * Stored lecture transcripts live under transcripts/. URLs, traversal, and
     * paths in other directories are not read as a lesson transcript.
     */
    public static function isStoredTranscriptPath(?string $path): bool
    {
        if (! is_string($path)) {
            return false;
        }

        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, "\0")) {
            return false;
        }
        if (preg_match('#^https?://#i', $path) === 1) {
            return false;
        }

        return str_starts_with($path, 'transcripts/');
    }

    /**
     * BC-псевдоним: имя говорило о диске `public`, чтение теперь disk-aware.
     *
     * @deprecated use sentencesFromStoredFile()
     *
     * @return list<array{formatted_time:string,start:float,end:float,text:string,safe_text:string}>
     */
    public static function sentencesFromPublicFile(?string $path): array
    {
        return self::sentencesFromStoredFile($path);
    }

    /**
     * @return list<array{formatted_time:string,start:float,end:float,text:string,safe_text:string}>
     */
    private static function parseFromDisk(string $disk, string $path): array
    {
        return Cache::rememberForever(self::cacheKey($disk, $path), function () use ($disk, $path): array {
            $data = json_decode(Storage::disk($disk)->get($path), true);
            $words = array_values(self::wordsFrom(is_array($data) ? $data : []));

            $sentences = [];
            $currentSentence = '';
            $sentenceStart = 0;
            $sentenceEnd = 0;

            foreach ($words as $index => $wordData) {
                if (empty($currentSentence)) {
                    $sentenceStart = (float) ($wordData['start'] ?? 0);
                }

                $word = self::wordText($wordData);
                $currentSentence .= $word.' ';
                $sentenceEnd = (float) ($wordData['end'] ?? $sentenceStart);

                if (self::endsSentence($word, $words, $index)) {
                    $sentences[] = self::makeSentence($sentenceStart, $sentenceEnd, $currentSentence);
                    $currentSentence = '';
                }
            }

            // «Хвост» лекции (даже если он без завершающего знака).
            if (! empty(trim($currentSentence))) {
                $sentences[] = self::makeSentence($sentenceStart, $sentenceEnd, $currentSentence);
            }

            return $sentences;
        });
    }

    /** Forget the current parse after a successful overwrite, even if mtime did not change. */
    public static function forgetCachedSentences(string $disk, string $path): void
    {
        Cache::forget(self::cacheKey($disk, $path));
    }

    private static function cacheKey(string $disk, string $path): string
    {
        // Версия разбора, диск и mtime отделяют старую разбивку и перезалитые файлы.
        $mtime = Storage::disk($disk)->lastModified($path);

        return 'transcript_sentences:v3:'.$disk.':'.hash('sha256', $path).':'.$mtime;
    }

    private static function wordText(mixed $word): string
    {
        return $word['punctuated_word'] ?? $word['word'] ?? '';
    }

    private static function endsSentence(string $word, array $words, int $index): bool
    {
        $word = trim($word);

        if (preg_match('/[.!?]\z/', $word)) {
            return true;
        }

        if (! preg_match('/[.!?][»›”’"\']+\z/u', $word)) {
            return false;
        }

        // «Стой!» — крикнул он. Тире и строчная буква продолжают прямую речь словами автора.
        $next = self::wordText($words[$index + 1] ?? []);
        $afterNext = self::wordText($words[$index + 2] ?? []);

        return ! preg_match('/^[—–-]\s*\p{Ll}/u', trim($next).' '.trim($afterNext));
    }

    /**
     * Достаём массив слов Deepgram из разных обёрток корня:
     *  - чистый ответ Deepgram:            { results: { channels: [...] } }
     *  - экспорт n8n (массив item-ов):     [ { json: { results: {...} } } ] или [ { results: {...} } ]
     *
     * Публичный: приёмная ручка транскрипта (LessonController::storeTranscript)
     * проверяет этим же разбором, есть ли в теле хоть одно слово, — чтобы не
     * записать уроку пустой транскрипт и не выдать его за готовый к нарезке.
     *
     * @param  array<mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public static function wordsFrom(array $data): array
    {
        // n8n заворачивает каждый item в массив, полезная нагрузка часто под ключом "json".
        $root = $data;
        if (! isset($root['results']) && isset($root[0]) && is_array($root[0])) {
            $root = $root[0]['json'] ?? $root[0];
        }

        $words = $root['results']['channels'][0]['alternatives'][0]['words'] ?? [];
        if (! is_array($words)) {
            return [];
        }

        // The ingest endpoint relies on this check before saving the transcript.
        // Reject malformed records rather than silently persisting a partial/empty transcript.
        foreach ($words as $word) {
            if (! is_array($word)) {
                return [];
            }
            $text = $word['punctuated_word'] ?? $word['word'] ?? null;
            if (! is_string($text) || trim($text) === '') {
                return [];
            }
            // Missing/null timestamps keep the historical fallback.
            // n8n may encode numeric timestamps as strings; accept finite
            // values only and convert at the sentence parser boundary.
            foreach (['start', 'end'] as $timestamp) {
                if (isset($word[$timestamp]) && (! is_numeric($word[$timestamp]) || ! is_finite((float) $word[$timestamp]))) {
                    return [];
                }
            }
        }

        return $words;
    }

    /**
     * @return array{formatted_time:string,start:float,end:float,text:string,safe_text:string}
     */
    private static function makeSentence(float|int $start, float|int $end, string $text): array
    {
        $seconds = (int) $start;
        $formattedTime = $seconds >= 3600 ? gmdate('H:i:s', $seconds) : gmdate('i:s', $seconds);

        return [
            'formatted_time' => $formattedTime,
            'start' => (float) $start,
            'end' => (float) $end,
            'text' => trim($text),
            'safe_text' => mb_strtolower(htmlspecialchars(trim($text), ENT_QUOTES)),
        ];
    }
}
