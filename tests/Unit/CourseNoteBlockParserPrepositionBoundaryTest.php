<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CourseNoteBlockParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CourseNoteBlockParserPrepositionBoundaryTest extends TestCase
{
    #[DataProvider('notes')]
    public function test_entry_preposition_must_be_a_standalone_word(string $note, ?int $entry, ?int $exit): void
    {
        $this->assertSame(['entry' => $entry, 'exit' => $exit], CourseNoteBlockParser::parse($note));
    }

    public static function notes(): array
    {
        return [
            'course size alone' => ['курс 16 блоков', null, null],
            'explicit entry after course size' => ['курс 16 блоков; вошёл с 5 блока', 5, null],
            'explicit exit after course size' => ['курс 16 блоков; ушёл после 8 блока', null, 8],
            'genuine exit before false suffix' => ['ушёл после: курс 3 блока', null, 3],
            'earlier standalone preposition retained' => ['с сентября: курс 3 блока', 3, null],
            'punctuation before standalone preposition' => ['(с 3 блока)', 3, null],
            'false suffix exactly at window edge' => ['курс '.str_repeat('я', 28).' 16 блоков', null, null],
            'window begins inside preceding code point' => ['курс '.str_repeat('я', 27).'  16 блоков', null, null],
            'legitimate preposition at window edge' => ['а: с '.str_repeat('я', 28).' 3 блока', 3, null],
            'preposition outside window' => ['с '.str_repeat('я', 29).' 3 блока', null, null],
        ];
    }
}
