<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityEvent;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use App\Support\StartChteniyaSrsDeck;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * H2107 — reading progress for a «Старт чтения» cohort student, and the
 * teacher-facing top stalled-lemma view.
 *
 * Reuses the two pipelines that already exist rather than building a third:
 * `activity_events` (via ActivityTracker::logEvent, event type
 * TYPE_READING_TOKEN_LOOKUP) for "which lemmas has this student looked up",
 * and the H2111 cohort SRS deck (StartChteniyaSrsDeck) for "which lemmas has
 * this student actually collected". No new table.
 */
final class StartChteniyaProgress
{
    /** How many of the pack's lemma-bearing tokens carry a lemma at all. */
    public static function lemmaBearingTokenCount(array $pack): int
    {
        $count = 0;
        foreach ($pack['sentences'] as $sentence) {
            foreach ($sentence['tokens'] as $token) {
                if (isset($token['lemma']) && $token['lemma'] !== '') {
                    $count++;
                }
            }
        }

        return $count;
    }

    /** Distinct lemma_slp1 values this student looked up in the given pack. */
    public static function lookedUpLemmasFor(User $user, string $packSlug): Collection
    {
        return DB::table('activity_events')
            ->where('user_id', $user->id)
            ->where('event_type', ActivityEvent::TYPE_READING_TOKEN_LOOKUP)
            ->get(['event_data'])
            ->map(fn ($row) => json_decode((string) $row->event_data, true) ?: [])
            ->filter(fn (array $data): bool => ($data['pack'] ?? null) === $packSlug)
            ->pluck('lemma_slp1')
            ->filter(fn ($lemma): bool => $lemma !== null && $lemma !== '')
            ->unique();
    }

    /** Percent of the pack's lemma-bearing tokens whose written lookup key has been viewed (0-100). */
    public static function lookupPercentFor(User $user, array $pack): int
    {
        $total = self::lemmaBearingTokenCount($pack);
        if ($total === 0) {
            return 0;
        }

        $lookedUp = self::lookedUpLemmasFor($user, (string) ($pack['slug'] ?? ''))->flip();
        $covered = 0;

        foreach ($pack['sentences'] as $sentence) {
            foreach ($sentence['tokens'] as $token) {
                if (! isset($token['lemma']) || $token['lemma'] === '') {
                    continue;
                }

                // Match the key recorded by ReadingPackController::logLookup().
                $key = trim((string) ($token['slp1'] ?? '')) ?: trim((string) $token['lemma']);

                if ($lookedUp->has($key)) {
                    $covered++;
                }
            }
        }

        return (int) round($covered / $total * 100);
    }

    /** Unique lemmas the student has collected into their private cohort deck. */
    public static function uniqueLemmaCountFor(User $user): int
    {
        StartChteniyaSrsDeck::deckFor($user);
        $deckIds = SrsDeck::query()
            ->where('user_id', $user->id)
            ->where(function ($query): void {
                $query->where('slug', StartChteniyaSrsDeck::DECK_SLUG)
                    ->orWhereIn('note_type_id', SrsNoteType::query()
                        ->where('key', StartChteniyaSrsDeck::NOTE_TYPE_KEY)
                        ->select('id'));
            })
            ->pluck('id');

        $field = 'fields->lemma_slp1';
        $cards = SrsCard::query()
            ->whereIn('deck_id', $deckIds)
            ->whereNotNull($field)
            ->where($field, '<>', '');

        // Cards are per pack; vocabulary is per lemma. SLP1 case distinguishes sounds.
        $connection = $cards->getConnection();
        $key = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
            ? $connection->raw('CAST('.$connection->getQueryGrammar()->wrap($field).' AS BINARY)')
            : $field;

        return $cards->distinct()->count($key);
    }

    /**
     * Top-N lemmas students keep looking up without ever adding to their deck —
     * "stalled" = lookups minus how many of the looking-up students actually
     * collected the lemma. Aggregated straight off activity_events; cohort scale
     * (dozens of students, a handful of packs) makes an in-PHP aggregation fine.
     *
     * @return Collection<int, array{pack:string, lemma_slp1:string, surface:string, lookups:int, students:int, added:int, stalled_score:int}>
     */
    public static function topStalledLemmas(int $limit = 10): Collection
    {
        $byLemma = [];

        DB::table('activity_events')
            ->where('event_type', ActivityEvent::TYPE_READING_TOKEN_LOOKUP)
            ->select('id', 'user_id', 'event_data')
            ->orderBy('id')
            ->each(function ($row) use (&$byLemma): void {
                $data = json_decode((string) $row->event_data, true) ?: [];
                $lemma = $data['lemma_slp1'] ?? null;
                if ($lemma === null || $lemma === '' || $row->user_id === null) {
                    return;
                }

                $pack = (string) ($data['pack'] ?? '');
                $key = StartChteniyaSrsDeck::cardKey(['pack' => $pack, 'lemma_slp1' => $lemma]);

                $byLemma[$key] ??= [
                    'pack' => $pack,
                    'lemma_slp1' => $lemma,
                    'surface' => (string) ($data['surface'] ?? $lemma),
                    'lookups' => 0,
                    'student_ids' => [],
                ];
                $byLemma[$key]['lookups']++;
                $byLemma[$key]['student_ids'][$row->user_id] = true;
            });

        $addedByLemma = self::addedCounts($byLemma);

        return collect($byLemma)
            ->map(function (array $row, string $key) use ($addedByLemma): array {
                $added = $addedByLemma[$key] ?? 0;

                return [
                    'pack' => $row['pack'],
                    'lemma_slp1' => $row['lemma_slp1'],
                    'surface' => $row['surface'],
                    'lookups' => $row['lookups'],
                    'students' => count($row['student_ids']),
                    'added' => $added,
                    'stalled_score' => $row['lookups'] - $added,
                ];
            })
            ->sortByDesc('stalled_score')
            ->values()
            ->take($limit);
    }

    /**
     * @param  array<string, array{pack: string, lemma_slp1: mixed, student_ids: array<int, true>}>  $byLemma
     * @return array<string, int>
     */
    private static function addedCounts(array $byLemma): array
    {
        $studentIds = [];
        foreach ($byLemma as $row) {
            $studentIds += $row['student_ids'];
        }

        $added = [];
        foreach (array_chunk(array_keys($studentIds), 500) as $studentBatch) {
            SrsCard::query()
                ->join('srs_decks', 'srs_decks.id', '=', 'srs_cards.deck_id')
                ->where(function ($query): void {
                    $query->where('srs_decks.slug', StartChteniyaSrsDeck::DECK_SLUG)
                        ->orWhereIn('srs_decks.note_type_id', SrsNoteType::query()
                            ->where('key', StartChteniyaSrsDeck::NOTE_TYPE_KEY)
                            ->select('id'));
                })
                ->whereIn('srs_decks.user_id', $studentBatch)
                ->select('srs_cards.id', 'srs_cards.fields', 'srs_decks.user_id as student_id')
                ->eachById(function (SrsCard $card) use ($byLemma, &$added): void {
                    $pack = $card->fields['pack'] ?? null;
                    $lemma = $card->fields['lemma_slp1'] ?? null;
                    if (! is_string($pack) || ! is_scalar($lemma)) {
                        return;
                    }

                    $key = StartChteniyaSrsDeck::cardKey(['pack' => $pack, 'lemma_slp1' => $lemma]);
                    $row = $byLemma[$key] ?? null;
                    if ($row !== null
                        && $row['pack'] === $pack
                        && $row['lemma_slp1'] === $lemma
                        && isset($row['student_ids'][$card->student_id])) {
                        $added[$key] = ($added[$key] ?? 0) + 1;
                    }
                }, column: 'srs_cards.id', alias: 'id');
        }

        return $added;
    }
}
