<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\GreetingName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GreetingNameCombiningMarksTest extends TestCase
{
    #[DataProvider('names')]
    public function test_keeps_attached_marks_without_changing_name_order(string $full, string $greeting, string $short): void
    {
        $this->assertSame($greeting, GreetingName::of($full));
        $this->assertSame($short, GreetingName::shortOf($full));
    }

    public static function names(): array
    {
        return [
            'Devanagari marks and virama' => ['कृष्ण शर्मा', 'कृष्ण', 'कृष्ण शर्मा'],
            'Devanagari vowel signs' => ['श्री राम', 'श्री', 'श्री राम'],
            'Devanagari conjunct' => ['आनन्द देव', 'आनन्द', 'आनन्द देव'],
            'decomposed IAST' => ["A\u{0304}rya Deva", "A\u{0304}rya", "A\u{0304}rya Deva"],
            'hyphenated IAST' => ["A\u{0304}rya-Deva Фиктивная", "A\u{0304}rya-Deva", "A\u{0304}rya-Deva Фиктивная"],
            'decomposed Cyrillic first token' => ["Але\u{0308}на Примерова", "Але\u{0308}на", "Але\u{0308}на Примерова"],
            'ordinary Cyrillic surname first' => ['Примерова Алёна', 'Алёна', 'Примерова Алёна'],
            'stressed known name after surname' => [
                "Фиктивная Мария\u{0301}", "Мария\u{0301}", "Фиктивная Мария\u{0301}",
            ],
            'stressed patronymic still excluded from short name' => [
                "Мария Примеровна\u{0301} Фиктивная", 'Мария', 'Мария Фиктивная',
            ],
            'medial stress in known name' => [
                "Фиктивная Ма\u{0301}рия", "Ма\u{0301}рия", "Фиктивная Ма\u{0301}рия",
            ],
            'existing yo fold with stress' => [
                "Фиктивная Алёна\u{0301}", "Алёна\u{0301}", "Фиктивная Алёна\u{0301}",
            ],
            'ordinary Cyrillic hyphen' => ['Анна-Мария Примерова', 'Анна-Мария', 'Анна-Мария Примерова'],
            'city cleanup' => ['Иллюстративная Мария, город', 'Мария', 'Иллюстративная Мария'],
            'detached leading mark' => ["\u{0301}Мария Примерова", 'Мария', 'Мария Примерова'],
            'detached marks only' => ["\u{0301} \u{093F}", 'Друг', ''],
            'marks do not turn initials into names' => ["А\u{0301} Б", 'Друг', ''],
            'single marked letter follows existing single-word rule' => ["A\u{0304}", "A\u{0304}", "A\u{0304}"],
        ];
    }
}
