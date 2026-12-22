<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\ImportCourseBlocksFromCsv;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class ImportCourseBlocksCsvDateTest extends TestCase
{
    #[DataProvider('invalidDates')]
    public function test_invalid_calendar_dates_return_null_instead_of_normalizing_or_throwing(string $input): void
    {
        $this->assertNull($this->parseDate($input, true));
        $this->assertNull($this->parseDate($input, false));
    }

    public static function invalidDates(): array
    {
        return [
            'February overflow' => ['31.02.2026'],
            'non-leap February' => ['29.02.2025'],
            'month overflow' => ['31.13.2026'],
            'zero day' => ['0.1.2026'],
            'wrong format' => ['not-a-date'],
            'unexpected suffix' => ['01.02.2026 trailing'],
            'NUL in date' => ["01.02.2026\0"],
        ];
    }

    #[DataProvider('validDates')]
    public function test_valid_dates_preserve_calendar_day_and_day_boundaries(string $input, string $expected): void
    {
        $this->assertSame($expected.' 00:00:00.000000', $this->parseDate($input, true)?->format('Y-m-d H:i:s.u'));
        $this->assertSame($expected.' 23:59:59.999999', $this->parseDate($input, false)?->format('Y-m-d H:i:s.u'));
    }

    public static function validDates(): array
    {
        return [
            'leap date' => ['29.02.2024', '2024-02-29'],
            'unpadded date' => ['1.2.2026', '2026-02-01'],
            'year end' => ['31.12.2026', '2026-12-31'],
        ];
    }

    private function parseDate(string $input, bool $startOfDay): ?Carbon
    {
        // Call only the parser; the command never runs, reads a CSV or writes course blocks.
        $command = (new ReflectionClass(ImportCourseBlocksFromCsv::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod($command, 'parseDate'))->invoke($command, $input, $startOfDay);
    }
}
