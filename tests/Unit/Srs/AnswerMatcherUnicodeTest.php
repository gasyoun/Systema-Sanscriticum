<?php

declare(strict_types=1);

namespace Tests\Unit\Srs;

use App\Models\SrsCard;
use App\Services\Srs\AnswerMatcher;
use PHPUnit\Framework\TestCase;

class AnswerMatcherUnicodeTest extends TestCase
{
    public function test_decomposed_iast_diacritics_are_an_exact_answer(): void
    {
        $card = new SrsCard;
        $card->setRawAttributes(['fields' => '{"back":"kṛṣṇa"}']);
        $matcher = new AnswerMatcher;

        $this->assertSame(AnswerMatcher::EXACT, $matcher->match($card, "  KR\u{0323}S\u{0323}N\u{0323}A  "));
        $this->assertNotSame(AnswerMatcher::EXACT, $matcher->match($card, 'krsna'));
    }

    public function test_canonical_forms_of_a_devanagari_nukta_match_exactly(): void
    {
        $card = new SrsCard;
        $card->setRawAttributes(['fields' => '{"back":"क़"}']);

        $this->assertSame(AnswerMatcher::EXACT, (new AnswerMatcher)->match($card, "\u{0915}\u{093c}"));
    }
}
