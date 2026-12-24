<?php

namespace Tests\Unit;

use App\Support\RasterImageMemory;
use PHPUnit\Framework\TestCase;

class RasterImageMemoryArithmeticTest extends TestCase
{
    public function test_large_estimates_cannot_wrap_into_available_memory(): void
    {
        $previousLimit = ini_get('memory_limit');
        $limit = memory_get_usage(true) + 32 * 1024 * 1024;
        $this->assertNotFalse(ini_set('memory_limit', (string) $limit));

        try {
            $this->assertTrue(RasterImageMemory::fits(64, 64, 6.5));
            $this->assertFalse(RasterImageMemory::fits(8192, 8192, 6.5));
            foreach ([6.5, 10.4, 15.0] as $bytesPerPixel) {
                $this->assertFalse(RasterImageMemory::fits(2147483647, 2147483647, $bytesPerPixel));
            }
            $this->assertFalse(RasterImageMemory::fits(1073741824, 1073741824, 16.0));
        } finally {
            ini_set('memory_limit', (string) $previousLimit);
        }
    }
}
