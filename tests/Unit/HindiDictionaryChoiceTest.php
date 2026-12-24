<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\HindiDictionaryDrills;
use App\Services\HindiKostinaDictionary;
use App\Services\HindiProgrammePlaylist;
use App\Services\HindiTranscriptDrillExtractor;
use Illuminate\Support\Facades\Cache;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCase;

final class HindiDictionaryChoiceTest extends TestCase
{
    public function test_multiple_choice_uses_distinct_distractors_not_accepted_alternatives(): void
    {
        $items = $this->service(['книга, том', 'книга', 'КНИГА!', 'тетрадь', 'ТЕТРАДЬ!', 'ручка'])->itemsFor('M1');
        $pick = collect($items)->firstWhere('type', HindiTranscriptDrillExtractor::TYPE_VOCAB_PICK);
        $this->assertNotNull($pick);
        $this->assertSame('synthetic-0-pick', $pick['id']);
        $this->assertSame('книга, том', $pick['answer']);
        $this->assertCount(3, $pick['choices']);
        $this->assertEqualsCanonicalizing(['книга, том', 'тетрадь', 'ручка'], $pick['choices']);
        $this->assertCount(1, array_filter($pick['choices'], fn (string $choice): bool => HindiDictionaryDrills::answersMatch($pick['answer'], $choice)));
        $this->assertCount(12, array_filter($items, fn (array $item): bool => $item['type'] === HindiTranscriptDrillExtractor::TYPE_TRANSLATE));
    }

    public function test_insufficient_distinct_wrong_choices_keep_translation_items_without_impossible_pick(): void
    {
        $items = $this->service(['книга, том', 'книга', 'тетрадь'])->itemsFor('M1');
        $this->assertCount(6, $items);
        $this->assertNotContains(HindiTranscriptDrillExtractor::TYPE_VOCAB_PICK, array_column($items, 'type'));
        $this->assertSame(['synthetic-0-tr', 'synthetic-0-rv', 'synthetic-1-tr', 'synthetic-1-rv', 'synthetic-2-tr', 'synthetic-2-rv'], array_column($items, 'id'));
    }

    public function test_distinct_first_three_choices_keep_stable_order_and_old_cache_is_not_used(): void
    {
        $service = $this->service(['книга', 'тетрадь', 'ручка', 'стол']);
        $key = 'hindi-kostina:drills:v2:M1';
        $stale = ['version' => hash('xxh128', 'synthetic-feed'), 'index' => ['items' => [['id' => 'stale']], 'positions' => ['stale' => 0]]];
        Cache::put($key, $stale, 3600);
        $items = $service->itemsFor('M1');
        $pick = collect($items)->firstWhere('type', HindiTranscriptDrillExtractor::TYPE_VOCAB_PICK);
        $this->assertNotNull($pick);
        $this->assertSame(['книга', 'ручка', 'тетрадь'], $pick['choices']);
        $this->assertSame($pick, $service->findItem('M1', $pick['id']));
        $this->assertSame($stale, Cache::get($key));
    }

    /** @param list<string> $glosses */
    private function service(array $glosses): HindiDictionaryDrills
    {
        config(['cache.default' => 'array']);
        $dictionary = new HindiKostinaDictionary;
        $entries = array_map(fn (string $ru, int $i): array => [
            'id' => 'synthetic-'.$i, 'module' => 'M1', 'hindi' => 'किताब'.$i, 'ru' => $ru,
        ], $glosses, array_keys($glosses));
        // Supply only a synthetic memoized feed; never load the actual dictionary
        // file or call the playlist/entitlement logic.
        (new ReflectionProperty(HindiKostinaDictionary::class, 'payload'))->setValue($dictionary, ['entries' => $entries]);
        (new ReflectionProperty(HindiKostinaDictionary::class, 'source'))->setValue($dictionary, 'synthetic-feed');
        $playlist = (new ReflectionClass(HindiProgrammePlaylist::class))->newInstanceWithoutConstructor();

        return new HindiDictionaryDrills($dictionary, $playlist);
    }
}
