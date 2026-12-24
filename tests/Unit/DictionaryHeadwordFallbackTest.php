<?php

namespace Tests\Unit;

use App\Models\DictionaryWord;
use PHPUnit\Framework\TestCase;

class DictionaryHeadwordFallbackTest extends TestCase
{
    public function test_blank_iast_does_not_hide_distinct_devanagari_spellings(): void
    {
        $short = new DictionaryWord(['iast' => " \t ", 'devanagari' => 'शिव', 'cyrillic' => 'шива', 'slug' => 'shiva']);
        $long = new DictionaryWord(['iast' => "\r\n", 'devanagari' => 'शिवा', 'cyrillic' => 'шива', 'slug' => 'shiva']);

        $this->assertSame('शिव', $short->headword());
        $this->assertSame('शिवा', $long->headword());
        $this->assertNotSame($short->headwordVariantKey(), $long->headwordVariantKey());
        $this->assertSame($short->slug, $long->slug);
    }

    public function test_first_nonblank_spelling_wins_in_existing_priority_order(): void
    {
        $this->assertSame('śiva', (new DictionaryWord(['iast' => ' śiva ', 'devanagari' => 'शिव', 'cyrillic' => 'шива', 'slug' => 'shiva']))->headword());
        $this->assertSame('шива', (new DictionaryWord(['iast' => ' ', 'devanagari' => "\t", 'cyrillic' => ' шива ', 'slug' => 'shiva']))->headword());
        $this->assertSame('shiva', (new DictionaryWord(['iast' => ' ', 'devanagari' => ' ', 'cyrillic' => ' ', 'slug' => ' shiva ']))->headword());
        $this->assertSame('', (new DictionaryWord)->headword());
    }
}
