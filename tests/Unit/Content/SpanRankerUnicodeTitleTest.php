<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use App\Services\Content\SpanRanker;
use PHPUnit\Framework\TestCase;

class SpanRankerUnicodeTitleTest extends TestCase
{
    /** Equal duration and symmetric position isolate the title score. */
    private function spans(string $first, string $second): array
    {
        return [
            ['start_seconds' => 0, 'end_seconds' => 60, 'title' => $first],
            ['start_seconds' => 60, 'end_seconds' => 120, 'title' => $second],
        ];
    }

    public function test_canonical_unicode_spellings_do_not_inflate_title_richness(): void
    {
        $spans = $this->spans("ātmā a\u{0304}tma\u{0304}", 'dharma artha');

        $this->assertSame([$spans[1]], SpanRanker::rank($spans, 1));
        $this->assertSame($spans, SpanRanker::rank($spans, 2));
    }

    public function test_canonically_equal_richness_keeps_the_existing_first_span_tiebreak(): void
    {
        $spans = $this->spans('ātmā', "ĀTMĀ a\u{0304}tma\u{0304}");

        $this->assertSame([$spans[0]], SpanRanker::rank($spans, 1));
        $this->assertSame($spans, SpanRanker::rank($spans, 2));
    }

    public function test_different_diacritics_stay_distinct_and_case_folding_stays_in_place(): void
    {
        $spans = $this->spans('DHARMA dharma', 'sa ṣa');

        $this->assertSame([$spans[1]], SpanRanker::rank($spans, 1));
        $this->assertSame($spans, SpanRanker::rank($spans, 2));

        $ordinary = $this->spans('Курс курс', 'Урок занятие');
        $this->assertSame([$ordinary[1]], SpanRanker::rank($ordinary, 1));
        $this->assertSame($ordinary, SpanRanker::rank($ordinary, 2));
    }
}
