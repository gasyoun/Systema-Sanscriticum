<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use App\Services\Content\QuotePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuotePolicyDandaCountTest extends TestCase
{
    public static function sentenceEndings(): array
    {
        return [
            'single danda' => ['वाक्यम्।', 1],
            'double danda' => ['वाक्यम्॥', 1],
            'two separated endings' => ['वाक्यम्। उदाहरणम्॥', 2],
            'adjacent dandas are one punctuation run' => ['वाक्यम्।।', 1],
            'mixed Devanagari and Cyrillic' => ['वाक्यम्। Пример?', 2],
            'adjacent mixed punctuation' => ['वाक्यम्!?॥', 1],
            'ordinary period and question-exclamation' => ['Пример. Вопрос?!', 2],
            'no ending' => ['धातुः', 0],
        ];
    }

    #[DataProvider('sentenceEndings')]
    public function test_sentence_endings_count_in_both_scripts(string $text, int $count): void
    {
        // Pure count of invented short text; no quote/output pipeline.
        $this->assertSame($count, QuotePolicy::sentenceCount($text));
    }
}
