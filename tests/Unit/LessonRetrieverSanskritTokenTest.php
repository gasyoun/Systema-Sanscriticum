<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Knowledge\LessonRetriever;
use App\Services\Support\Faq\RuTextNormalizer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class LessonRetrieverSanskritTokenTest extends TestCase
{
    public function test_devanagari_query_retrieves_the_exact_word_without_stripping_marks(): void
    {
        $scores = $this->sparseScores('धर्मः', ['धर्मः', 'धर्म', 'योगः']);
        $this->assertSame([1], array_keys($scores));
        $this->assertGreaterThan(0.0, $scores[1]);
    }

    public function test_decomposed_iast_query_matches_canonically_equivalent_chunk(): void
    {
        $scores = $this->sparseScores("a\u{0304}tmā", ['ātmā', 'atma', 'योगः']);
        $this->assertSame([1], array_keys($scores));
        $this->assertGreaterThan(0.0, $scores[1]);
    }

    public function test_existing_cyrillic_stemming_and_punctuation_remain_supported(): void
    {
        $scores = $this->sparseScores('УРОК!', ['Занятие', 'словарь']);
        $this->assertSame([1], array_keys($scores));
        $this->assertGreaterThan(0.0, $scores[1]);
        $this->assertSame([], $this->sparseScores('!?', ['словарь']));
    }

    /** @param list<string> $texts @return array<int, float> */
    private function sparseScores(string $query, array $texts): array
    {
        // Exercise only the actual in-memory BM25 scoring leg, not access checks,
        // model hydration, external embeddings, or real transcript records.
        $retriever = (new ReflectionClass(LessonRetriever::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(LessonRetriever::class, 'normalizer'))->setValue($retriever, new RuTextNormalizer);
        $rows = [];
        foreach ($texts as $index => $text) {
            $rows[] = (object) ['id' => $index + 1, 'text' => $text];
        }

        return (new ReflectionMethod(LessonRetriever::class, 'sparseLeg'))->invoke($retriever, $query, $rows);
    }
}
