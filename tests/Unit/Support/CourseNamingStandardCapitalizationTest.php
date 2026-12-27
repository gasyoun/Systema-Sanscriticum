<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\CourseNamingStandard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CourseNamingStandardCapitalizationTest extends TestCase
{
    #[DataProvider('names')]
    public function test_objective_rules_are_case_insensitive_without_changing_existing_exceptions(string $name, array $rules): void
    {
        $this->assertSame($rules, array_column(CourseNamingStandard::violations($name), 'rule'));
    }

    public static function names(): array
    {
        return [
            'capital word in parentheses' => ['Синтетический курс (Часть 2) 2027', ['chast_spelled_out']],
            'capital word after number' => ['Синтетический курс 2 ЧАСТЬ 2027', ['chast_spelled_out']],
            'capital abbreviation outside' => ['Синтетический курс Ч.2 2027', ['ch_bare']],
            'lowercase word in parentheses' => ['Синтетический курс (часть 2) 2027', ['chast_spelled_out']],
            'lowercase word after number' => ['Синтетический курс 2 часть 2027', ['chast_spelled_out']],
            'lowercase abbreviation outside' => ['Синтетический курс ч.2 2027', ['ch_bare']],
            'capital abbreviation inside' => ['Синтетический курс (Ч. 2) 2027', []],
            'capital abbreviation in note' => ['Синтетический курс (проверка, Ч.2)', []],
            'ordinary title prefix' => ['Синтетический курс Частная практика 2027', []],
            'word without part number' => ['Синтетический курс Часть', []],
            'existing potok rule' => ['Синтетический курс 3 ПОТОК 2027', ['potok_bare']],
            'existing pipe and violation order' => ['Синтетический курс | Ч.2 2027', ['ch_bare', 'pipe_separator']],
        ];
    }
}
