<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\RepliesReviewStats;
use PHPUnit\Framework\TestCase;

final class RepliesReviewStatsTest extends TestCase
{
    public function test_only_abstentions_do_not_produce_a_zero_success_estimate(): void
    {
        $summary = RepliesReviewStats::summarize(['na', 'na']);

        $this->assertSame(2, $summary['n']);
        $this->assertSame(2, $summary['na']);
        $this->assertSame(0, $summary['n_decisive']);
        $this->assertNull($summary['ok_share']);
        $this->assertNull($summary['ok_plus_minor_share']);
        $this->assertNull($summary['wilson95']);
    }

    public function test_decisive_non_ok_reviews_have_a_zero_rate_but_a_nonzero_upper_bound(): void
    {
        $summary = RepliesReviewStats::summarize(['minor', 'wrong', 'na']);

        $this->assertSame(2, $summary['n_decisive']);
        $this->assertSame(0.0, $summary['ok_share']);
        $this->assertSame(0.5, $summary['ok_plus_minor_share']);
        $this->assertSame([0.0, 0.6576], $summary['wilson95']);
    }
}
