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

    #[DataProvider('typedScripts')]
    public function test_copying_a_prompt_is_not_a_reading_or_a_near_miss(array $fields, string $typed, string $grade): void
    {
        $card = new SrsCard(['fields' => $fields]);

        $this->assertSame($grade, (new AnswerMatcher)->match($card, $typed));
    }

    public static function typedScripts(): array
    {
        $word = ['devanagari' => 'देव', 'iast' => 'deva', 'cyrillic' => 'дева', 'translation' => 'бог'];

        return [
            'visible secondary IAST' => [$word, '( DEVA )', AnswerMatcher::MISS],
            'visible Cyrillic' => [['cyrillic' => 'дева', 'translation' => 'бог'], 'дева', AnswerMatcher::MISS],
            'hidden reading' => [$word, 'Дева', AnswerMatcher::EXACT],
            'duplicate reading' => [['iast' => '0', 'cyrillic' => '(0)', 'translation' => 'ноль'], '0', AnswerMatcher::MISS],
            'prompt near answer' => [['iast' => 'rama', 'meaning' => 'rāma'], 'Rama', AnswerMatcher::MISS],
            'ordinary typo' => [$word, 'бох', AnswerMatcher::SOFT],
            'same primary' => [['cyrillic' => 'рама', 'translation' => 'Рама'], 'рама', AnswerMatcher::EXACT],
            'explicit alternative' => [$word + ['alt_answers' => ['deva']], 'DEVA', AnswerMatcher::EXACT],
            'only alternatives' => [['front' => 'ноль', 'alts' => 'zero|0'], '0', AnswerMatcher::EXACT],
        ];
    }

    public function test_legacy_alternatives_still_split_on_delimiters(): void
    {
        $card = new SrsCard(['fields' => ['translation' => 'царь', 'alts' => 'правитель; монарх|государь, владыка']]);
        foreach (['правитель', 'монарх', 'государь', 'владыка'] as $answer) {
            $this->assertSame(AnswerMatcher::EXACT, (new AnswerMatcher)->match($card, $answer));
        }
    }

    public function test_terminal_danda_is_not_a_letter_or_internal_word_separator(): void
    {
        $matcher = new AnswerMatcher;
        $this->assertSame('रामः।वनम्', $matcher->normalize('रामः।वनम्॥'));
        $this->assertSame('।॥', $matcher->normalize('।॥'));
        $this->assertSame('знак ।', $matcher->normalize('знак ।'));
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
            ['रामः', 'रामः।', AnswerMatcher::EXACT],
            ['रामः॥', 'रामः', AnswerMatcher::EXACT],
            ['rāmaḥ', "ra\u{0304}maḥ\u{00A0}।", AnswerMatcher::EXACT],
            ['अध्याय 10', 'अध्याय 10।', AnswerMatcher::EXACT],
            ['रामः वनम्', 'रामः।वनम्', AnswerMatcher::SOFT],
            ['रामः', 'राम', AnswerMatcher::SOFT],
            ['rāmaḥ', 'ramaḥ', AnswerMatcher::SOFT],
            ['अं', 'अ', AnswerMatcher::SOFT],
            ['सोऽहम्', 'सोहम्', AnswerMatcher::SOFT],
            ['।', '।', AnswerMatcher::EXACT],
            ['॥', '।', AnswerMatcher::SOFT],
            ['रामः', '।', AnswerMatcher::MISS],
        ];
    }
}
