<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\ImportBuhlerParadigmsSrsDeck;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class BuhlerParadigmLabelParserTest extends TestCase
{
    public function test_unicode_spacing_does_not_merge_lemma_and_case_label(): void
    {
        foreach (["\u{00A0}", "\u{202F}", "\u{2003}", "\t", ' '] as $space) {
            $this->assertSame(
                ['bhānuḥ', 'I., sg.'],
                $this->split("bhānuḥ{$space}I., sg."),
            );
        }
        $this->assertSame(['gir', 'N., A., V., pl.'], $this->split("\u{00A0}gir\u{202F}N., A., V., pl.\u{00A0}"));
    }

    public function test_plain_labels_and_missing_label_keep_existing_meaning(): void
    {
        $this->assertSame(['gir', 'Abl., Gen., sg.'], $this->split('gir Abl., Gen., sg.'));
        $this->assertSame(['gir', 'N., A., V., pl.'], $this->split('gir N., A., V., pl.'));
        $this->assertSame(['madhu', ''], $this->split('madhu'));
    }

    private function split(string $value): array
    {
        $command = (new ReflectionClass(ImportBuhlerParadigmsSrsDeck::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(ImportBuhlerParadigmsSrsDeck::class, 'splitLemmaAndLabel'))->invoke($command, $value);
    }
}
