<?php

declare(strict_types=1);

namespace App\Services\Srs;

use App\Models\SrsCard;
use App\Models\SrsDeck;
use SplPriorityQueue;

/**
 * Sample wrong multiple-choice answers from the same deck (Memrise P2).
 * Prefers similar answer length; never includes the correct card's answer text.
 */
final class DistractorSampler
{
    /**
     * @return list<string> exactly $count unique wrong answers when the deck has enough cards
     */
    public function sample(SrsDeck $deck, SrsCard $correct, int $count = 3): array
    {
        $correctAnswer = CardFace::answer($correct);
        if ($correctAnswer === '' || $count < 1) {
            return [];
        }

        $correctLen = mb_strlen($correctAnswer);
        $correctKey = mb_strtolower($correctAnswer);

        $seen = [];
        $seenNumeric = [];
        $best = new SplPriorityQueue;
        $sequence = 0;

        $others = SrsCard::query()
            ->select(['id', 'fields'])
            ->where('deck_id', $deck->id)
            ->where('id', '!=', $correct->id)
            ->orderBy('id')
            ->cursor();

        foreach ($others as $card) {
            $answer = CardFace::answer($card);
            $key = mb_strtolower($answer);
            if ($answer === '' || $key === $correctKey) {
                continue;
            }

            // Collection::unique compared numeric strings loosely (e.g. "01" and
            // "1e0"). Keep those exact PHP comparisons, including overflow cases.
            if (is_numeric($key)) {
                if (in_array($key, $seenNumeric)) {
                    continue;
                }
                $seenNumeric[] = $key;
            } else {
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }

            // The heap discards the farthest/latest answer. Sequence preserves
            // the stable source order when two unique answers are equally close.
            $best->insert($answer, [abs(mb_strlen($answer) - $correctLen), $sequence++]);
            if ($best->count() > $count) {
                $best->extract();
            }
        }

        return array_reverse(iterator_to_array($best, false));
    }

    /**
     * Build a shuffled list of choice strings including the correct answer.
     *
     * @return list<array{text: string, correct: bool}>
     */
    public function choices(SrsDeck $deck, SrsCard $correct, int $wrongCount = 3): array
    {
        $answer = CardFace::answer($correct);
        $items = [['text' => $answer, 'correct' => true]];

        foreach ($this->sample($deck, $correct, $wrongCount) as $wrong) {
            $items[] = ['text' => $wrong, 'correct' => false];
        }

        shuffle($items);

        return $items;
    }
}
