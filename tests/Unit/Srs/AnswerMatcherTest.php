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

    public function test_imported_alternatives_are_complete_answers(): void
    {
        $card = new SrsCard(['fields' => [
            'translation' => 'царь',
            'alt_answers' => ['правитель', 'вождь, глава'],
        ]]);
        $matcher = new AnswerMatcher;
        $this->assertSame(AnswerMatcher::EXACT, $matcher->match($card, 'правитель'));
        $this->assertSame(AnswerMatcher::EXACT, $matcher->match($card, 'вождь, глава'));
        $this->assertSame(AnswerMatcher::MISS, $matcher->match($card, 'вождь'));
        $this->assertSame(AnswerMatcher::MISS, $matcher->match($card, 'Array'));
    }

    public function test_exact_alternative_outranks_a_soft_match_on_the_primary_answer(): void
    {
        $matcher = new AnswerMatcher;
        $typed = 'дхарму';
        $fields = ['translation' => 'дхарма'];

        $this->assertSame(AnswerMatcher::SOFT, $matcher->match(new SrsCard(['fields' => $fields]), $typed));

        $fields['alt_answers'] = [$typed];
        $this->assertSame(AnswerMatcher::EXACT, $matcher->match(new SrsCard(['fields' => $fields]), $typed));
    }

    public function test_legacy_alternatives_still_split_on_delimiters(): void
    {
        $card = new SrsCard(['fields' => ['translation' => 'царь', 'alts' => 'правитель; монарх|государь, владыка']]);
        foreach (['правитель', 'монарх', 'государь', 'владыка'] as $answer) {
            $this->assertSame(AnswerMatcher::EXACT, (new AnswerMatcher)->match($card, $answer));
        }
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
