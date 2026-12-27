<?php

declare(strict_types=1);

namespace App\Support;

/**
 * H8792 — the «original sentence + highlighted target» line for a recall card.
 *
 * The one-week recall pilot needs the learner to come back to the SENTENCE they
 * tapped the word in, not to an isolated lemma: a bare `form -> gloss` pair is a
 * vocabulary drill, while reading recall is «where did I meet this word». The two
 * extra card fields (`sentence`, `target`) are written once, server-side, at save
 * time from the pinned pack (positions-only POST — see ReadingPackController), so
 * this class only PARSES what is already stored. It never re-reads a pack, which
 * keeps a card readable even if a future freeze renames a slug.
 *
 * Deliberately tiny and font-agnostic: it returns escaped HTML for one line, with
 * the target wrapped in a single `<mark>` when it can be located verbatim in the
 * sentence. Sandhi-joined surface forms are stored as the FEED spells them in both
 * places, so a miss means the feed itself disagrees — the sentence is then shown
 * unmarked rather than guessed at (no fuzzy matching, no second linguistcs layer).
 */
final class RecallContext
{
    /** Blade-independent: identical string for the reader panel and the review face. */
    public static function html(array $fields): string
    {
        $sentence = trim((string) ($fields['sentence'] ?? ''));
        if ($sentence === '') {
            return '';
        }

        $escaped = e($sentence);
        $target = trim((string) ($fields['target'] ?? ''));
        if ($target !== '') {
            $pattern = '/(?<![\p{L}\p{M}])'.preg_quote($target, '/').'(?![\p{L}\p{M}])/u';
            if (preg_match($pattern, $sentence, $match, PREG_OFFSET_CAPTURE) === 1) {
                $pos = $match[0][1];
                $escaped = e(substr($sentence, 0, $pos))
                    .'<mark class="rounded-sm bg-amber-500/20 px-0.5 text-amber-200">'.e($target).'</mark>'
                    .e(substr($sentence, $pos + strlen($target)));
            }
        }

        return '<span lang="sa-Latn" class="italic">'.$escaped.'</span>';
    }

    /** True when this card carries a sentence worth showing above the prompt. */
    public static function present(array $fields): bool
    {
        return trim((string) ($fields['sentence'] ?? '')) !== '';
    }
}
