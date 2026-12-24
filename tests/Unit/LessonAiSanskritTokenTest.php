<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Knowledge\LessonAiService;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class LessonAiSanskritTokenTest extends TestCase
{
    public function test_devanagari_words_keep_virama_and_visarga_when_selecting_fragments(): void
    {
        $lines = [
            ['t' => 10, 'text' => 'Пример: धर्मः.'],
            ['t' => 20, 'text' => 'Другая форма: कर्मः.'],
        ];

        $this->assertSame([$lines[0]], $this->pick($lines, 'धर्मः'));
    }

    public function test_nfd_and_nfc_iast_match_in_question_and_transcript(): void
    {
        $lines = [
            ['t' => 10, 'text' => "Пример: pa\u{0304}ni\u{0304}."],
            ['t' => 20, 'text' => 'Далее pānī.'],
            ['t' => 30, 'text' => 'Другая тема: karma.'],
        ];

        $this->assertSame([$lines[0], $lines[1]], $this->pick($lines, 'Что pānī?'));
        $this->assertSame([$lines[0], $lines[1]], $this->pick($lines, "Что pa\u{0304}ni\u{0304}?"));
    }

    /** @param list<array{t:int,text:string}> $lines */
    private function pick(array $lines, string $question): array
    {
        config(['knowledge.lesson_ai.part_chars' => 2000]);
        // In-memory selection only: no lesson storage or AI client.
        $service = (new ReflectionClass(LessonAiService::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(LessonAiService::class, 'pickLines'))->invoke($service, $lines, $question);
    }
}
