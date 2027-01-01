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
        // Bühler paradigm cells imported from Memrise keep the inflected form
        // separately from the lemma/label metadata (see ImportBuhlerParadigmsSrsDeck).
        'form',
    ];

    public static function prompt(SrsCard $card): string
    {
        $fields = $card->fields ?? [];
        $lemma = trim((string) ($fields['lemma'] ?? ''));
        $label = trim((string) ($fields['label'] ?? ''));
        $form = trim((string) ($fields['form'] ?? ''));
        if ($lemma !== '' && $label !== '' && $form !== '') {
            return $lemma.' '.$label;
        }

        return self::firstNonEmpty($fields, self::PROMPT_KEYS);
    }

    public static function answer(SrsCard $card): string
    {
        return self::firstNonEmpty($card->fields ?? [], self::ANSWER_KEYS);
    }

    /**
     * The requested side of the card and any explicit typing alternatives.
     *
     * @return list<string>
     */
    public static function acceptableAnswers(SrsCard $card): array
    {
        $fields = $card->fields ?? [];
        $out = [];
        $reverse = $card->direction === 'back_front';
        $primary = $reverse ? self::prompt($card) : self::answer($card);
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

        if ($reverse) {
            foreach (['devanagari', 'iast', 'cyrillic'] as $key) {
                $v = trim((string) ($fields[$key] ?? ''));
                if ($v !== '') {
                    $out[] = $v;
                }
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
