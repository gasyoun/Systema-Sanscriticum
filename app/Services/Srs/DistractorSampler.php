<?php

declare(strict_types=1);

namespace App\Services\Srs;

use App\Models\SrsCard;
use App\Models\SrsDeck;
use Illuminate\Support\Collection;
use Normalizer;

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
        $correctAnswer = preg_replace('/[ \t\r\n\f]+/', ' ', CardFace::answer($correct));
        if ($correctAnswer === '' || $count < 1) {
            return [];
        }

        $correctLen = mb_strlen($correctAnswer);
        $correctKey = $this->comparableAnswer($correctAnswer);

        /** @var Collection<int, SrsCard> $others */
        $others = SrsCard::query()
            ->where('deck_id', $deck->id)
            ->where('id', '!=', $correct->id)
            ->get();

        $candidates = $others
            ->map(fn (SrsCard $c) => preg_replace('/[ \t\r\n\f]+/', ' ', CardFace::answer($c)))
            ->filter(fn (string $a) => $a !== '' && $this->comparableAnswer($a) !== $correctKey)
            ->uniqueStrict(fn (string $a) => $this->comparableAnswer($a))
            ->values();

        if ($candidates->isEmpty()) {
            return [];
        }

        $sorted = $candidates
            ->sortBy(fn (string $a) => abs(mb_strlen($a) - $correctLen))
            ->values();

        $picked = $sorted->take($count)->all();

        // If the deck is thin, pad is impossible — return what we have.
        return array_values($picked);
    }

    private function comparableAnswer(string $answer): string
    {
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($answer, Normalizer::FORM_C);
            if ($normalized !== false) {
                $answer = $normalized;
            }
        }

        return mb_strtolower($answer);
    }

    /**
     * Build a shuffled list of choice strings including the correct answer.
     *
     * @return list<array{text: string, correct: bool}>
     */
    public function choices(SrsDeck $deck, SrsCard $correct, int $wrongCount = 3): array
    {
        $wrongAnswers = $this->sample($deck, $correct, $wrongCount);
        if ($wrongAnswers === []) {
            return [];
        }
        $items = [['text' => CardFace::answer($correct), 'correct' => true]];

        foreach ($wrongAnswers as $wrong) {
            $items[] = ['text' => $wrong, 'correct' => false];
        }

        shuffle($items);

        return $items;
    }
}
