<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Knowledge\LessonAiService;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class LessonAiFragmentBudgetTest extends TestCase
{
    public function test_oversized_highest_ranked_fragment_does_not_hide_relevant_short_fragments(): void
    {
        $lines = [
            ['t' => 10, 'text' => str_repeat('дхарма карма йога ', 200)],
            ['t' => 20, 'text' => 'Здесь объясняется дхарма.'],
            ['t' => 30, 'text' => 'Совсем другая тема.'],
            ['t' => 40, 'text' => 'Далее карма и йога.'],
        ];
        $this->assertSame([$lines[1], $lines[3]], $this->pick($lines));
    }

    public function test_nonfitting_later_fragment_does_not_stop_selection_of_smaller_rows(): void
    {
        $lines = [
            ['t' => 10, 'text' => 'йога'],
            ['t' => 20, 'text' => 'дхарма карма йога '.str_repeat('а', 1600)],
            ['t' => 30, 'text' => 'дхарма карма '.str_repeat('б', 500)],
        ];
        $picked = $this->pick($lines);
        $this->assertSame([$lines[0], $lines[1]], $picked);
        $this->assertLessThanOrEqual(2000, array_sum(array_map(fn (array $line): int => mb_strlen($line['text']), $picked)));
    }

    public function test_line_count_cap_and_irrelevant_fragments_remain_unchanged(): void
    {
        $lines = array_map(fn (int $i): array => ['t' => $i, 'text' => 'дхарма'], range(1, 31));
        $this->assertSame(array_slice($lines, 0, 30), $this->pick($lines));
        $this->assertSame([], $this->pick([['t' => 1, 'text' => 'Синтетическая другая тема.']]));
    }

    /**
     * @param  list<array{t:int,text:string}>  $lines
     * @return list<array{t:int,text:string}>
     */
    private function pick(array $lines): array
    {
        config(['knowledge.lesson_ai.part_chars' => 2000]);
        // Call only the actual in-memory selector, not transcript storage,
        // authorization, AI clients or model calls.
        $service = (new ReflectionClass(LessonAiService::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(LessonAiService::class, 'pickLines'))->invoke($service, $lines, 'дхарма карма йога');
    }
}
