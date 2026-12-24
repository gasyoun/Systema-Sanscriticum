<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\ImportKocherginaLesson1SrsDeck;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

final class KocherginaLesson1CsvShapeTest extends TestCase
{
    public function test_extra_unquoted_columns_are_rejected_instead_of_truncating_the_gloss(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CSV row 3');

        $this->parse("col_a,col_b\nkalpita,пример\nkalpita2,(m,n) условный перевод\n");
    }

    public function test_quoted_commas_and_optional_gloss_remain_unchanged(): void
    {
        $this->assertSame([
            ['iast' => 'kalpita', 'translation_ru' => '(m,n) условный перевод, пример', 'notes' => '(m,n)'],
            ['iast' => 'kalpita2', 'translation_ru' => '(m, n) пример', 'notes' => '(m, n)'],
            ['iast' => 'kalpita3', 'translation_ru' => '', 'notes' => null],
            ['iast' => 'kalpita4', 'translation_ru' => '', 'notes' => null],
        ], $this->parse(<<<'CSV'
col_a,col_b
kalpita,"(m,n) условный перевод, пример"
kalpita2,"(m, n) пример"

kalpita3,
kalpita4
,пропустить
CSV));
    }

    private function parse(string $csv): array
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-lesson1-');
        $this->assertIsString($path);
        try {
            file_put_contents($path, $csv);
            $command = (new ReflectionClass(ImportKocherginaLesson1SrsDeck::class))->newInstanceWithoutConstructor();

            return (new ReflectionMethod(ImportKocherginaLesson1SrsDeck::class, 'readCsv'))->invoke($command, $path);
        } finally {
            unlink($path);
        }
    }
}
