<?php

declare(strict_types=1);

namespace App\Services\Srs;

use App\Models\SrsCard;

/**
 * Resolve prompt / answer strings from heterogeneous card field maps
 * (Memrise import, Dictionary seeder, Anki, Kochergina, game onboarding).
 */
final class CardFace
{
    /** @var list<string> */
    private const PROMPT_KEYS = ['devanagari', 'iast', 'cyrillic', 'front', 'lemma', 'surface', 'prompt_ru'];

    /** @var list<string> */
    private const ANSWER_KEYS = [
        'translation',
        'translation_ru',
        'translation_en',
        'meaning',
        'back',
        'gloss',
        // H8792 — a reading-pack card (cohort «Старт чтения» / a course pack) carries the
        // tapped FORM as `surface` and the Russian gloss as `gloss_ru`, so before this it
        // had neither a prompt nor an answer on the review face: the one-week recall loop
        // rendered an empty card. Both keys are the pack's own field names, not a new shape.
        'gloss_ru',
        'gloss_en',
        // Grammar Lab exercise cards store their Russian prompt and answer here.
        'answer',
    ];

    public static function prompt(SrsCard $card): string
    {
        return self::firstNonEmpty($card->fields ?? [], self::PROMPT_KEYS);
    }

    public static function answer(SrsCard $card): string
    {
        return self::firstNonEmpty($card->fields ?? [], self::ANSWER_KEYS);
    }

    /**
     * All acceptable typing answers: primary answer + alt_answers (comma/semicolon/pipe).
     *
     * @return list<string>
     */
    public static function acceptableAnswers(SrsCard $card): array
    {
        $fields = $card->fields ?? [];
        $out = [];
        $primary = self::answer($card);
        if ($primary !== '') {
            $out[] = $primary;
        }

        $alts = $fields['alt_answers'] ?? $fields['alts'] ?? '';
        // Anki and Memrise store complete alternatives, including punctuation.
        $parts = is_array($alts) ? $alts : (preg_split('/[,;|]/u', (string) $alts) ?: []);
        foreach ($parts as $part) {
            if (is_string($part) && trim($part) !== '') {
                $out[] = trim($part);
            }
        }

        // Also accept reverse-script prompts as typed answers when they exist.
        foreach (['devanagari', 'iast', 'cyrillic'] as $key) {
            $v = trim((string) ($fields[$key] ?? ''));
            if ($v !== '') {
                $out[] = $v;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $keys
     */
    private static function firstNonEmpty(array $fields, array $keys): string
    {
        foreach ($keys as $key) {
            $v = trim((string) ($fields[$key] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }

        return '';
    }
}
