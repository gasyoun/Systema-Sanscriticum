<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\KocherginaExerciseSource;
use Tests\TestCase;

class KocherginaExerciseSourceTest extends TestCase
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
        $path = tempnam(sys_get_temp_dir(), 'synthetic-heading-');
        $this->assertIsString($path);
        $this->path = $path;
        file_put_contents($path, $contents);
        config(['homework.auto_open.source_path' => $path]);
        KocherginaExerciseSource::flush();

        return new KocherginaExerciseSource;
    }

    public function test_malformed_numerals_do_not_shadow_canonical_lessons_or_merge_sections(): void
    {
        $source = $this->source(<<<'MD'
Занятие III
Упражнения
Valid three.
Занятие IIII
Упражнения
Malformed four.
Занятие IV
Упражнения
Valid four.
Занятие IIX
Упражнения
Malformed ten.
Занятие X
Упражнения
Valid ten.
Занятие VX
Упражнения
Malformed five.
MD);

        $this->assertSame('Valid three.', $source->forLesson(3));
        $this->assertSame('Valid four.', $source->forLesson(4));
        $this->assertSame('Valid ten.', $source->forLesson(10));
        $this->assertNull($source->forLesson(5));
    }

    public function test_all_forty_canonical_headings_remain_readable(): void
    {
        $numerals = explode(' ', 'I II III IV V VI VII VIII IX X XI XII XIII XIV XV XVI XVII XVIII XIX XX XXI XXII XXIII XXIV XXV XXVI XXVII XXVIII XXIX XXX XXXI XXXII XXXIII XXXIV XXXV XXXVI XXXVII XXXVIII XXXIX XL');
        $lines = [];
        foreach ($numerals as $index => $roman) {
            $lines[] = "# > Занятие\u{00A0}{$roman}  ";
            $lines[] = 'Упражнения';
            $lines[] = 'Synthetic exercise '.($index + 1);
        }
        $source = $this->source(implode("\n", $lines));

        foreach ($numerals as $index => $roman) {
            $this->assertSame('Synthetic exercise '.($index + 1), $source->forLesson($index + 1), $roman);
        }
        $this->assertNull($source->forLesson(0));
        $this->assertNull($source->forLesson(41));
    }
}
