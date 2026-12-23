<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * H3206 — practice items from Kostina's module dictionaries.
 *
 * Flag default OFF. Access = owns ≥1 Hindi lesson (H2441). No LLM.
 */
final class HindiDictionaryDrills
{
    public const TRANSLATE_CAP = 24;

    public const REVERSE_CAP = 8;

    public function __construct(
        private readonly HindiKostinaDictionary $dictionary,
        private readonly HindiProgrammePlaylist $playlist,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('features.hindi_dictionary_drills', false);
    }

    public function userCanAccess(User $user): bool
    {
        return $this->playlist->itemsFor($user)->isNotEmpty();
    }

    /**
     * @return list<array{
     *     id: string,
     *     type: string,
     *     prompt: string,
     *     answer: string,
     *     alternative_answers?: list<string>,
     *     lemma: string,
     *     choices: list<string>|null,
     *     module: string
     * }>
     */
    public function itemsFor(string $module): array
    {
        return $this->moduleIndex($module)['items'];
    }

    /** @return array{entries: array, items: array} */
    public function moduleView(string $module): array
    {
        $entries = $this->dictionary->entriesFor($module);

        return ['entries' => $entries, 'items' => $this->moduleIndex($module, $entries)['items']];
    }

    /** @return array{items: array, positions: array} */
    private function moduleIndex(string $module, ?array $entries = null): array
    {
        if (! $this->dictionary->isModule($module)) {
            return ['items' => [], 'positions' => []];
        }

        // Only the 12 known module keys are ever written, never user answers or item IDs.
        $key = 'hindi-kostina:drills:v4:'.$module;
        $version = $this->dictionary->version();
        $cached = Cache::get($key);
        if (($cached['version'] ?? null) === $version) {
            return $cached['index'];
        }

        $items = $this->buildItems($module, $entries ?? $this->dictionary->entriesFor($module));
        $positions = [];
        foreach ($items as $position => $item) {
            $positions[$item['id']] ??= $position;
        }
        $index = ['items' => $items, 'positions' => $positions];
        Cache::put($key, ['version' => $version, 'index' => $index], 3600);

        return $index;
    }

    private function buildItems(string $module, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $items = [];
        $slice = array_slice($entries, 0, self::TRANSLATE_CAP);
        $reverseGlosses = array_map(fn (array $entry): string => $this->shortGloss($entry['ru']), array_slice($slice, 0, self::REVERSE_CAP));
        $glossCounts = array_count_values($reverseGlosses);
        foreach ($slice as $i => $entry) {
            $items[] = [
                'id' => $entry['id'].'-tr',
                'type' => HindiTranscriptDrillExtractor::TYPE_TRANSLATE,
                'prompt' => 'Как по-русски: '.$entry['hindi'],
                'answer' => $entry['ru'],
                'lemma' => $entry['hindi'],
                'choices' => null,
                'module' => $module,
            ];
            if ($i < self::REVERSE_CAP) {
                $gloss = $glossCounts[$reverseGlosses[$i]] > 1 ? $entry['ru'] : $reverseGlosses[$i];
                $items[] = [
                    'id' => $entry['id'].'-rv',
                    'type' => HindiTranscriptDrillExtractor::TYPE_TRANSLATE,
                    'prompt' => 'Как по-хинди: '.$gloss,
                    'answer' => $entry['hindi'],
                    'alternative_answers' => $this->reverseAlternatives($gloss, $entry['hindi'], $entries),
                    'lemma' => $entry['hindi'],
                    'choices' => null,
                    'module' => $module,
                ];
            }
        }
        if (count($slice) >= 3) {
            $answer = $slice[0]['ru'];
            $choices = [$answer];
            $seen = [];
            foreach (array_slice($slice, 1) as $entry) {
                $candidate = $entry['ru'];
                $key = HindiTranscriptDrillExtractor::normalizeAnswer($candidate);
                if ($key === '' || isset($seen[$key]) || self::answersMatch($answer, $candidate)) {
                    continue;
                }
                $seen[$key] = true;
                $choices[] = $candidate;
                if (count($choices) === 3) {
                    break;
                }
            }
            // A multiple-choice card needs two distinct answers the same
            // answer checker will actually treat as wrong.
            if (count($choices) < 3) {
                return $items;
            }
            $items[] = [
                'id' => $slice[0]['id'].'-pick',
                'type' => HindiTranscriptDrillExtractor::TYPE_VOCAB_PICK,
                'prompt' => 'Как по-русски: '.$slice[0]['hindi'],
                'answer' => $answer,
                'lemma' => $slice[0]['hindi'],
                'choices' => $this->stableShuffle($choices, $slice[0]['id']),
                'module' => $module,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findItem(string $module, string $itemId): ?array
    {
        $index = $this->moduleIndex($module);
        $position = $index['positions'][$itemId] ?? null;

        return $position === null ? null : $index['items'][$position];
    }

    /**
     * Match the complete Russian prompt against the authored glosses in this module.
     * Use the same exact/explicit-alternative rules as the forward exercises.
     *
     * @return list<string>
     */
    private function reverseAlternatives(string $gloss, string $answer, array $entries): array
    {
        $alternatives = [];
        foreach ($entries as $entry) {
            if (self::answersMatch($entry['ru'], $gloss)
                && ! self::answersMatch($answer, $entry['hindi'])) {
                $alternatives[] = $entry['hindi'];
            }
        }

        return array_values(array_unique($alternatives));
    }

    /** @param  array<string,mixed>  $item */
    public static function itemAnswerMatches(array $item, string $given): bool
    {
        foreach ([$item['answer'], ...($item['alternative_answers'] ?? [])] as $answer) {
            if (self::answersMatch($answer, $given)) {
                return true;
            }
        }

        return false;
    }

    public static function answersMatch(string $expected, string $given): bool
    {
        if (HindiTranscriptDrillExtractor::answersMatch($expected, $given)) {
            return true;
        }
        $stripped = trim((string) preg_replace('/\([^)]*\)/u', '', $expected));
        if ($stripped !== '' && $stripped !== $expected
            && HindiTranscriptDrillExtractor::answersMatch($stripped, $given)) {
            return true;
        }
        $parts = preg_split('/[,;\/]|—|–/u', $expected) ?: [];
        foreach ($parts as $part) {
            $part = trim((string) preg_replace('/\([^)]*\)/u', '', $part));
            if ($part !== '' && HindiTranscriptDrillExtractor::answersMatch($part, $given)) {
                return true;
            }
        }

        return false;
    }

    public function probe(): array
    {
        $modules = [];
        $itemTotal = 0;
        foreach ($this->dictionary->modules() as $mod) {
            $n = count($this->itemsFor($mod['id']));
            $itemTotal += $n;
            $modules[] = [
                'module' => $mod['id'],
                'label' => $mod['label'],
                'entries' => $mod['count'],
                'items' => $n,
            ];
        }

        return [
            'flag' => $this->enabled(),
            'path' => $this->dictionary->storePath(),
            'entry_total' => array_sum(array_column($modules, 'entries')),
            'item_total' => $itemTotal,
            'modules' => $modules,
        ];
    }

    private function shortGloss(string $ru): string
    {
        $parts = preg_split('/[,;]/u', $ru) ?: [$ru];
        $first = trim((string) $parts[0]);

        return $first !== '' ? $first : $ru;
    }

    /**
     * @param  list<string>  $choices
     * @return list<string>
     */
    private function stableShuffle(array $choices, string $seed): array
    {
        $out = $choices;
        $n = count($out);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = hexdec(substr(hash('sha256', $seed.'-'.$i), 0, 8)) % ($i + 1);
            [$out[$i], $out[$j]] = [$out[$j], $out[$i]];
        }

        return array_values($out);
    }
}
