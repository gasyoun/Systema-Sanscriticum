<?php

declare(strict_types=1);

namespace App\Services\Reading;

use App\Models\User;
use App\Services\Recall\RecallPilot;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Support\Facades\DB;

/**
 * H8792 — the ONE token-save path, extracted from ReadingPackController when the
 * H8792 pilot pushed that controller over the 20 kB token gate.
 *
 * Behaviour is byte-for-byte the H2111 contract it replaces, plus the pilot's
 * optional recall prompt:
 *
 *  - the client sends only POSITIONS; lemma/gloss/locus are read server-side from
 *    the pinned feed, so a forged POST cannot inject text into a deck;
 *  - the card is keyed pack|lemma_slp1, so a repeated save is `duplicate` and
 *    creates nothing;
 *  - on the pilot course the SRS card and its one-week prompt are written in ONE
 *    transaction, and only when the card is actually created.
 *
 * Returns `['status' => added|duplicate|no_lemma|not_found, 'word' => string]`.
 * The controller maps `not_found` to a 404; everything else is a flash message.
 */
final class ReadingWordCollector
{
    /**
     * @param  array<string,mixed>  $pack
     * @param  array<string,mixed>  $token
     * @return array{status:string,word:string}
     */
    public function collect(
        User $user,
        ?string $course,
        array $pack,
        int $sentenceIndex,
        int $tokenIndex,
        bool $scheduleRecall,
    ): array {
        $sentence = $pack['sentences'][$sentenceIndex] ?? null;
        if (! is_array($sentence)) {
            return ['status' => 'not_found', 'word' => ''];
        }

        $token = $sentence['tokens'][$tokenIndex] ?? null;
        if (! is_array($token)) {
            return ['status' => 'not_found', 'word' => ''];
        }

        $lemma = trim((string) ($token['lemma'] ?? ''));
        if ($lemma === '') {
            return ['status' => 'no_lemma', 'word' => (string) ($token['form'] ?? '')];
        }

        $glossRu = $token['gloss_ru']['surface'] ?? ($token['gloss_ru']['lemma'] ?? '');

        $fields = [
            'pack' => (string) ($pack['slug'] ?? ''),
            // slp1 is the LEMMA in SLP1 in this feed (siddhi -> sidDi), which is what the
            // H2106 TSV's lemma_slp1 column holds — so both writers key on the same value.
            'lemma_slp1' => trim((string) ($token['slp1'] ?? '')) ?: $lemma,
            'surface' => (string) ($token['form'] ?? ''),
            'gloss_ru' => (string) $glossRu,
            'gloss_en' => (string) ($token['gloss'] ?? ''),
            'locus' => (string) ($sentence['n'] ?? ''),
        ];

        $deck = StartChteniyaSrsDeck::deckFor($user);

        if (isset(StartChteniyaSrsDeck::existingKeys($deck)[StartChteniyaSrsDeck::cardKey($fields)])) {
            return ['status' => 'duplicate', 'word' => $lemma];
        }

        DB::transaction(function () use ($user, $course, $pack, $sentenceIndex, $tokenIndex, $token, $deck, $fields, $scheduleRecall): void {
            StartChteniyaSrsDeck::createCard($deck, $fields);

            if ($scheduleRecall && $course !== null) {
                app(RecallPilot::class)->schedule(
                    user: $user,
                    course: $course,
                    pack: $pack,
                    sentenceIndex: $sentenceIndex,
                    tokenIndex: $tokenIndex,
                    token: $token,
                );
            }
        });

        return ['status' => 'added', 'word' => $lemma];
    }
}
