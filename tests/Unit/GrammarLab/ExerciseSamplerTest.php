<?php

declare(strict_types=1);

namespace Tests\Unit\GrammarLab;

use App\Services\GrammarLab\ExerciseSampler;
use PHPUnit\Framework\TestCase;

final class ExerciseSamplerTest extends TestCase
{
    public function test_fraction_rounds_up_the_unique_sample_pool(): void
    {
        $ids = array_map(fn (int $i): string => 'ex:grammar-lab:synthetic-'.$i, range(0, 6));
        $sampler = new ExerciseSampler;
        $expected = ['ex:grammar-lab:synthetic-2', 'ex:grammar-lab:synthetic-4'];

        self::assertSame($expected, $sampler->draw($ids, 0.2, 'invented-sample-seed'));
        self::assertSame($expected, $sampler->draw(array_reverse($ids), 0.2, 'invented-sample-seed'));
        self::assertSame($expected, $sampler->draw([...$ids, $ids[2], $ids[2], ''], 0.2, 'invented-sample-seed'));
    }
}
