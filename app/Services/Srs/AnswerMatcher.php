<?php

declare(strict_types=1);

namespace App\Services\Srs;

use App\Models\SrsCard;
use Normalizer;

/**
 * Typing-mode answer check (Memrise P2 + P2b cheapest path: romanized-in + normalize).
 * Exact (case/space-insensitive) → match; near-miss Levenshtein → soft match.
 */
final class AnswerMatcher
{
    public const EXACT = 'exact';

    public const SOFT = 'soft';

    public const MISS = 'miss';

    public function canGrade(SrsCard $card): bool
    {
        if ($card->direction === 'back_front' && CardFace::answer($card) === '') {
            return false;
        }

        return $this->answers($card) !== [];
    }

    /**
     * @return self::EXACT|self::SOFT|self::MISS
     */
    public function match(SrsCard $card, string $typed): string
    {
        $typedNorm = $this->normalize($typed);
        if ($typedNorm === '') {
            return self::MISS;
        }

        $answers = $this->answers($card);
        if (in_array($typedNorm, $answers, true)) {
            return self::EXACT;
        }

        // An explicitly accepted spelling wins, but copying the question
        // isn't a typo, even when it differs from the answer by one letter.
        if ($this->isPrompt($card, $typedNorm)) {
            return self::MISS;
        }

        foreach ($answers as $answer) {
            if ($this->isSoftMatch($typedNorm, $answer)) {
                return self::SOFT;
            }
        }

        return self::MISS;
    }

    private function isPrompt(SrsCard $card, string $normalized): bool
    {
        if ($card->direction === 'back_front') {
            return $normalized === $this->normalize(CardFace::answer($card));
        }

        // The review face shows IAST alongside Devanagari when both exist.
        return $normalized === $this->normalize(CardFace::prompt($card))
            || $normalized === $this->normalize((string) ($card->fields['iast'] ?? ''));
    }

    /** @return list<string> */
    private function answers(SrsCard $card): array
    {
        $answers = array_map($this->normalize(...), CardFace::acceptableAnswers($card));
        // Keep a hidden reading, not a second copy of either visible spelling.
        $reading = $this->normalize((string) ($card->fields['cyrillic'] ?? ''));
        if ($card->direction !== 'back_front' && $reading !== '' && ! $this->isPrompt($card, $reading)) {
            $answers[] = $reading;
        }

        return array_values(array_filter($answers, static fn (string $answer): bool => $answer !== ''));
    }

    public function normalize(string $s): string
    {
        $s = trim($s);
        // IAST diacritics and Devanagari nukta may arrive as combining marks.
        if (class_exists(Normalizer::class)) {
            $nfc = Normalizer::normalize($s, Normalizer::FORM_C);
            if ($nfc !== false) {
                $s = $nfc;
            }
        }
        $s = mb_strtolower($s);
        // Collapse internal whitespace; strip common punctuation noise.
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        $s = preg_replace('/[.,;:!?«»"\'()]+/u', '', $s) ?? $s;

        // A terminal danda is sentence punctuation, like a full stop. Do not
        // strip internal verse boundaries or a standalone punctuation answer.
        $s = preg_replace('/([\p{sc=Latin}\p{sc=Devanagari}\p{N}]\p{M}*)\s*[।॥]+\s*$/u', '$1', $s) ?? $s;

        // ё → е (Russian typing).
        $s = str_replace('ё', 'е', $s);

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private function isSoftMatch(string $a, string $b): bool
    {
        $maxLen = max(mb_strlen($a), mb_strlen($b));
        if ($maxLen === 0 || $a === $b) {
            return false;
        }
        // Allow 1 edit for short strings, 2 for longer.
        // PHP levenshtein() is byte-wise and mis-counts UTF-8 (Cyrillic/Devanagari).
        $threshold = $maxLen <= 6 ? 1 : 2;
        $dist = $this->mbLevenshtein($a, $b);

        return $dist > 0 && $dist <= $threshold;
    }

    /** Codepoint-aware Levenshtein for short student answers. */
    private function mbLevenshtein(string $a, string $b): int
    {
        $aa = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $bb = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $m = count($aa);
        $n = count($bb);
        if ($m === 0) {
            return $n;
        }
        if ($n === 0) {
            return $m;
        }

        $prev = range(0, $n);
        for ($i = 0; $i < $m; $i++) {
            $curr = [$i + 1];
            for ($j = 0; $j < $n; $j++) {
                $cost = $aa[$i] === $bb[$j] ? 0 : 1;
                $curr[] = min(
                    $curr[$j] + 1,
                    $prev[$j + 1] + 1,
                    $prev[$j] + $cost,
                );
            }
            $prev = $curr;
        }

        return $prev[$n];
    }
}
