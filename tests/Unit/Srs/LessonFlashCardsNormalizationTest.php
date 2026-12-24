<?php

declare(strict_types=1);

namespace Tests\Unit\Srs;

use App\Services\Srs\LessonFlashCardsSync;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class LessonFlashCardsNormalizationTest extends TestCase
{
    public function test_nested_pair_shapes_preserve_whole_json_without_array_casts(): void
    {
        $normalize = new ReflectionMethod(LessonFlashCardsSync::class, 'normalize');

        foreach ([
            ['front' => 'धर्म', 'back' => ['долг', 'закон']],
            ['question' => ['phrase' => 'कर्म', 'context' => 'example'], 'answer' => 'действие'],
            [['term' => 'ज्ञान'], 'знание'],
            ['राम', ['имя героя', 'имя царя']],
            ['unexpected' => ['nested' => 'value']],
        ] as $entry) {
            $this->assertSame(
                [json_encode($entry, JSON_UNESCAPED_UNICODE), null],
                $normalize->invoke(null, $entry),
            );
        }

        foreach ([
            [['front' => ' गुरु ', 'back' => ' учитель '], ['गुरु', 'учитель']],
            [['question' => 'śiṣya', 'answer' => 'ученик'], ['śiṣya', 'ученик']],
            [['term' => 'ज्ञान', 'definition' => 'знание'], ['ज्ञान', 'знание']],
            [['राम', 'имя героя'], ['राम', 'имя героя']],
            [' one ', ['one', null]],
            [0, ['0', null]],
            [['front' => 'x', 'back' => null], ['x', null]],
            [['front' => null, 'back' => 'x'], ['', 'x']],
            [[], ['[]', null]],
        ] as [$entry, $expected]) {
            $this->assertSame($expected, $normalize->invoke(null, $entry));
        }
    }
}
