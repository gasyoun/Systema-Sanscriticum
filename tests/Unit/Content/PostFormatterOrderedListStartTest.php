<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use App\Services\Content\PostFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PostFormatterOrderedListStartTest extends TestCase
{
    #[DataProvider('starts')]
    public function test_ordered_list_start_is_preserved_in_all_formats(string $start, string $first, string $second): void
    {
        $html = '<ol'.$start.'><li><p><strong>धर्मः</strong></p></li><li><p>ātmā</p></li></ol>';
        $plain = $first.". धर्मः\n".$second.'. ātmā';
        $telegram = $first.". <b>धर्मः</b>\n".$second.'. ātmā';

        $this->assertSame($plain, PostFormatter::toPlain($html));
        $this->assertSame($telegram, PostFormatter::toTelegramHtml($html));
        // The two labels, punctuation, separator and Sanskrit terms are all BMP.
        $this->assertSame(14 + strlen($first) + strlen($second), PostFormatter::telegramLength($html));
    }

    public static function starts(): array
    {
        return [
            'default' => ['', '1', '2'],
            'continued' => [' start="5"', '5', '6'],
            'crosses two digits' => [' start="9"', '9', '10'],
            'two digits' => [' start="10"', '10', '11'],
            'zero' => [' start="0"', '0', '1'],
            'negative' => [' start="-2"', '-2', '-1'],
            'padded decimal' => [' start=" 005 "', '5', '6'],
            'signed decimal' => [' start="+5"', '5', '6'],
            'empty' => [' start=""', '1', '2'],
            'invalid' => [' start="5x"', '1', '2'],
            'fraction' => [' start="5.5"', '1', '2'],
            'overflow' => [' start="99999999999999999999999999"', '1', '2'],
            'would overflow next item' => [' start="'.PHP_INT_MAX.'"', '1', '2'],
            'largest safe final item' => [' start="'.(PHP_INT_MAX - 1).'"', (string) (PHP_INT_MAX - 1), (string) PHP_INT_MAX],
            'smallest safe offset' => [' start="'.(PHP_INT_MIN + 1).'"', (string) (PHP_INT_MIN + 1), (string) (PHP_INT_MIN + 2)],
        ];
    }

    public function test_nested_lists_use_independent_numbering_and_keep_unordered_bullets(): void
    {
        $html = '<ol start="5"><li><p>धर्मः</p><ol start="10"><li>ātmā</li></ol></li><li>deva</li></ol>'
            .'<ul start="5"><li>śrī</li></ul>';
        $expected = "5. धर्मः\n\n10. ātmā\n6. deva\n• śrī";

        $this->assertSame($expected, PostFormatter::toPlain($html));
        $this->assertSame($expected, PostFormatter::toTelegramHtml($html));
        $this->assertSame(32, PostFormatter::telegramLength($html));
    }
}
