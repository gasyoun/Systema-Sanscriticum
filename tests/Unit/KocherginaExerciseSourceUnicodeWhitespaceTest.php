<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\KocherginaExerciseSource;
use Tests\TestCase;

class KocherginaExerciseSourceUnicodeWhitespaceTest extends TestCase
{
    private ?string $path = null;

    protected function tearDown(): void
    {
        KocherginaExerciseSource::flush();
        if ($this->path !== null) {
            unlink($this->path);
        }

        parent::tearDown();
    }

    private function source(string $contents): KocherginaExerciseSource
    {
        $path = tempnam(sys_get_temp_dir(), 'synthetic-unicode-heading-');
        $this->assertIsString($path);
        $this->path = $path;
        file_put_contents($path, $contents);
        config(['homework.auto_open.source_path' => $path]);
        KocherginaExerciseSource::flush();

        return app(KocherginaExerciseSource::class);
    }

    public function test_a_spaced_heading_is_still_the_boundary_between_two_lessons(): void
    {
        $source = $this->source(implode("\n", [
            'Занятие I',
            'Упражнения',
            'Синтетическое упражнение один.',
            "Занятие II\u{202F}",
            'Упражнения',
            'Синтетическое упражнение два.',
        ]));

        $this->assertSame('Синтетическое упражнение один.', $source->forLesson(1));
        $this->assertSame('Синтетическое упражнение два.', $source->forLesson(2));
    }

    public function test_unicode_spacing_normalizes_markers_but_not_exercise_body(): void
    {
        $body = "Вымышленная строка\u{202F}один.\nВымышленная строка\u{2009}два.";
        $source = $this->source(implode("\n", [
            "# >\u{2003}Занятие\u{2009}IV\u{2003}",
            "Упражнения на повторение графики и слов\u{202F}",
            'Синтетический текст вне блока.',
            "\u{2009}Упражнения\u{202F}",
            $body,
            "Занятие V\u{2009}",
            'Упражнения',
            'Синтетическое упражнение пять.',
        ]));

        $this->assertSame($body, $source->forLesson(4));
        $this->assertSame('Синтетическое упражнение пять.', $source->forLesson(5));
    }

    public function test_padding_does_not_make_an_invalid_roman_number_canonical(): void
    {
        $source = $this->source(implode("\n", [
            'Занятие III',
            'Упражнения',
            'Синтетическое упражнение три.',
            "Занятие IIII\u{2009}",
            'Упражнения',
            'Неканонический заголовок.',
            "Занятие IV\u{202F}",
            'Упражнения',
            'Синтетическое упражнение четыре.',
        ]));

        $this->assertSame('Синтетическое упражнение три.', $source->forLesson(3));
        $this->assertSame('Синтетическое упражнение четыре.', $source->forLesson(4));
        $this->assertNull($source->forLesson(0));
        $this->assertNull($source->forLesson(41));
    }
}
