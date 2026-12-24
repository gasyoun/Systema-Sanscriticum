<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Bot\TelegramFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TelegramFormatterLiteralCodeTest extends TestCase
{
    #[DataProvider('examples')]
    public function test_inline_code_is_literal_and_other_formatting_is_unchanged(string $input, string $html, string $plain): void
    {
        $this->assertSame($html, TelegramFormatter::toHtml($input));
        $this->assertSame($plain, TelegramFormatter::toPlain($input));
    }

    public static function examples(): array
    {
        return [
            'asterisks' => ['Схема: `**gam**`', 'Схема: <code>**gam**</code>', 'Схема: **gam**'],
            'underscores' => ['Схема: `_dhātu_`', 'Схема: <code>_dhātu_</code>', 'Схема: _dhātu_'],
            'embedded literal separators' => ['`a__b__c`', '<code>a__b__c</code>', 'a__b__c'],
            'outside emphasis and multiple code spans' => [
                '`**gam**` / **dhātu** / _śiva_ / `a__b__c`',
                '<code>**gam**</code> / <b>dhātu</b> / <i>śiva</i> / <code>a__b__c</code>',
                '**gam** / dhātu / śiva / a__b__c',
            ],
            'escaped text' => [
                '`a < b & ś > 0`',
                '<code>a &lt; b &amp; ś &gt; 0</code>',
                'a < b & ś > 0',
            ],
            'literal markup example with actual outside HTML' => [
                '`<b>śiva</b>` <b>gam</b>',
                '<code>&lt;b&gt;śiva&lt;/b&gt;</code> <b>gam</b>',
                '<b>śiva</b> gam',
            ],
            'ordinary code' => ['`gam`', '<code>gam</code>', 'gam'],
            'unclosed opening' => ['`gam', '`gam', '`gam'],
            'unclosed closing' => ['gam`', 'gam`', 'gam`'],
            'empty pair' => ['``', '``', '``'],
            'extra outer ticks' => ['``gam``', '`<code>gam</code>`', '`gam`'],
            'line feed' => ["`line\nnext`", "`line\nnext`", "`line\nnext`"],
            'carriage return' => ["`line\rnext`", "`line\nnext`", "`line\nnext`"],
        ];
    }
}
