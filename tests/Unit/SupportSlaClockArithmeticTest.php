<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SupportSlaClock;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SupportSlaClockArithmeticTest extends TestCase
{
    public function test_working_seconds_accumulate_across_quiet_hours_before_rounding(): void
    {
        $clock = new SupportSlaClock;
        $at = static fn (string $value): CarbonImmutable => CarbonImmutable::parse($value, 'Europe/Moscow');

        $this->assertSame(15, $clock->workingMinutesBetween(
            $at('2026-01-03 21:59:30'),
            $at('2026-01-04 09:14:30'),
        ));
        $this->assertSame(14, $clock->workingMinutesBetween(
            $at('2026-01-03 21:59:30'),
            $at('2026-01-04 09:14:29'),
        ));
        $this->assertSame(15, $clock->workingMinutesBetween(
            $at('2026-01-03 21:55:00'),
            $at('2026-01-04 09:10:00'),
        ));
        $this->assertSame(0, $clock->workingMinutesBetween(
            $at('2026-01-03 22:00:00'),
            $at('2026-01-04 09:00:00'),
        ));
        $this->assertSame(0, $clock->workingMinutesBetween(
            $at('2026-01-04 10:00:00'),
            $at('2026-01-04 09:00:00'),
        ));
    }
}
