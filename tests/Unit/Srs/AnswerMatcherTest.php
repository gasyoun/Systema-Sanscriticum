<?php

declare(strict_types=1);

namespace Tests\Unit\Srs;

use App\Models\SrsCard;
use App\Services\Srs\AnswerMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AnswerMatcherTest extends TestCase
{
    #[DataProvider('answers')]
    public function test_typing_grade_normalizes_spacing_after_punctuation(string $expected, string $typed, string $grade): void
    {
        $card = new SrsCard(['fields' => ['translation' => $expected]]);

        $this->assertSame($grade, (new AnswerMatcher)->match($card, $typed));
    }

    public static function answers(): array
    {
        return [
            ['бог', "\u{00A0}БОГ\u{00A0}", AnswerMatcher::EXACT],
            ['бог', '( бог )', AnswerMatcher::EXACT],
            ['бог творец', 'бог , творец', AnswerMatcher::EXACT],
            ['а', '( )', AnswerMatcher::MISS],
            ['бог', 'бох', AnswerMatcher::SOFT],
            ['бог', 'собака', AnswerMatcher::MISS],
            ['guṇa', "gun\u{0323}a", AnswerMatcher::EXACT],
        ];
    }
}
