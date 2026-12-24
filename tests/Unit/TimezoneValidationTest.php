<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Timezone;
use PHPUnit\Framework\TestCase;

final class TimezoneValidationTest extends TestCase
{
    public function test_embedded_nul_returns_false_instead_of_escaping_boolean_validator(): void
    {
        foreach (["Europe/Moscow\0", "\0", "UTC\0invalid"] as $invalid) {
            $this->assertFalse(Timezone::isValid($invalid));
        }
    }

    public function test_existing_valid_and_invalid_timezones_keep_their_results(): void
    {
        foreach (['Europe/Moscow', 'Europe/Madrid', 'America/Los_Angeles', 'UTC'] as $valid) {
            $this->assertTrue(Timezone::isValid($valid));
        }
        foreach ([null, '', 'Not/AZone', str_repeat('x', 65)] as $invalid) {
            $this->assertFalse(Timezone::isValid($invalid));
        }
    }
}
