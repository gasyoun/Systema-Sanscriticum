<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\HindiKostinaDictionary;
use ReflectionProperty;
use Tests\TestCase;

final class HindiKostinaDictionaryShapeTest extends TestCase
{
    public function test_malformed_required_rows_do_not_hide_valid_dictionary_entries(): void
    {
        $valid = [
            ['id' => 'a', 'module' => 'M1', 'hindi' => ' किताब ', 'ru' => ' книга ', 'page' => '7', 'gender' => 'f', 'examples' => ['пример']],
            ['id' => 2, 'module' => 'M1', 'hindi' => 'पानी', 'ru' => 'вода', 'page' => 8, 'examples' => [3, null]],
        ];
        $expected = $this->dictionary($valid)->entriesFor('M1');
        $this->assertSame([
            ['id' => 'a', 'module' => 'M1', 'page' => 7, 'hindi' => 'किताब', 'ru' => 'книга', 'gender' => 'f', 'examples' => ['пример']],
            ['id' => '2', 'module' => 'M1', 'page' => 8, 'hindi' => 'पानी', 'ru' => 'вода', 'gender' => '', 'examples' => ['3', '']],
        ], $expected);

        $mixed = [
            'invalid row',
            array_replace($valid[0], ['module' => ['M1']]),
            $valid[0],
            array_replace($valid[0], ['hindi' => ['invalid']]),
            array_replace($valid[0], ['ru' => ['invalid']]),
            array_replace($valid[0], ['id' => ['invalid']]),
            array_replace($valid[0], ['module' => 'M2']),
            $valid[1],
        ];
        $this->assertSame($expected, $this->dictionary($mixed)->entriesFor('M1'));
    }

    public function test_malformed_optional_metadata_is_ignored_without_losing_valid_word(): void
    {
        $dictionary = $this->dictionary([[
            'id' => 'a', 'module' => 'M1', 'hindi' => 'किताब', 'ru' => 'книга',
            'page' => ['invalid'], 'gender' => ['invalid'], 'examples' => ['пример', ['invalid'], 5, null],
        ]]);
        $this->assertSame([
            ['id' => 'a', 'module' => 'M1', 'page' => 0, 'hindi' => 'किताब', 'ru' => 'книга', 'gender' => '', 'examples' => ['пример', '5', '']],
        ], $dictionary->entriesFor('M1'));
        $this->assertSame([], $this->dictionary('invalid entries')->entriesFor('M1'));
    }

    private function dictionary(mixed $entries): HindiKostinaDictionary
    {
        $dictionary = new HindiKostinaDictionary;
        // Entire feed is synthetic, injected into the existing decoded memo.
        (new ReflectionProperty(HindiKostinaDictionary::class, 'payload'))->setValue($dictionary, ['entries' => $entries]);

        return $dictionary;
    }
}
