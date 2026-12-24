<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\PhoneCountrySuggest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneCountrySuggestInternationalPrefixTest extends TestCase
{
    #[DataProvider('prefixExamples')]
    public function test_explicit_international_prefixes_and_legacy_ambiguities(?string $prefix, ?string $expected): void
    {
        self::assertSame($expected, PhoneCountrySuggest::fromPhone($prefix));
    }

    /** @return array<string, array{?string, ?string}> */
    public static function prefixExamples(): array
    {
        // Prefix-only examples, never actual contacts. The constructed zero
        // suffix exists solely to exercise the old 11-digit trunk branch.
        $trunk = '89'.str_repeat('0', 9);

        return [
            'Japan plus' => ['+81', 'Япония'],
            'Japan 00' => ['0081', 'Япония'],
            'Korea plus' => ['+82', 'Южная Корея'],
            'Korea 00' => ['0082', 'Южная Корея'],
            'Vietnam plus' => ['+84', 'Вьетнам'],
            'Vietnam 00' => ['0084', 'Вьетнам'],
            'China plus' => ['+86', 'Китай'],
            'China 00' => ['0086', 'Китай'],
            'leading whitespace' => [" \t+81", 'Япония'],
            'spaced plus' => ['+8 2', 'Южная Корея'],
            'spaced 00' => ['0 0 84', 'Вьетнам'],
            'bare 81' => ['81', null],
            'bare 82' => ['82', null],
            'bare 84' => ['84', null],
            'bare 86' => ['86', null],
            'ambiguous trunk' => ['8 41', null],
            'non-leading plus' => ['8+1', null],
            'local Russian trunk' => [$trunk, 'Россия'],
            'existing explicit 89 branch' => ['+'.$trunk, 'Россия'],
            'existing international 00 89 branch' => ['00'.$trunk, 'Россия'],
            'Russia plus' => ['+7', 'Россия'],
            'Russia 00' => ['007', 'Россия'],
            'ambiguous +1' => ['+1', null],
            'ambiguous 001' => ['001', null],
            'Switzerland plus' => ['+41', 'Швейцария'],
            'Switzerland 00' => ['0041', 'Швейцария'],
            'Switzerland bare' => ['41', 'Швейцария'],
            'longer mapped code' => ['+371', 'Латвия'],
            'unknown country plus' => ['+80', null],
            'unknown country 00' => ['0080', null],
            'null' => [null, null],
            'empty' => ['', null],
        ];
    }
}
