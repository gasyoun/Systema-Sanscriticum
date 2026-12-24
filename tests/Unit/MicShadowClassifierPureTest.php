<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Support\MicShadowClassifier;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class MicShadowClassifierPureTest extends TestCase
{
    public function test_two_early_negations_do_not_hide_a_later_unblocked_winner(): void
    {
        $rule = static fn (string $category, array $negations): array => [
            'category' => $category,
            'patterns' => ['synthetic'],
            'negations' => $negations,
            'enabled' => true,
        ];
        $class = new ReflectionClass(MicShadowClassifier::class);
        $classifier = $class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($classifier, [
            'synthetic-plane' => [
                $rule('blocked-a', ['blocked']),
                $rule('blocked-b', ['blocked']),
                $rule('blocked-c', ['blocked']),
                $rule('winner', []),
                $rule('runner', []),
            ],
            'all-blocked-plane' => [
                $rule('blocked-a', ['blocked']),
                $rule('blocked-b', ['blocked']),
                $rule('blocked-c', ['blocked']),
            ],
        ]);

        $this->assertSame([
            ['category' => 'winner', 'reason' => 'keyword:synthetic'],
            [
                ['category' => 'blocked-a', 'reason' => 'negation:blocked'],
                ['category' => 'blocked-b', 'reason' => 'negation:blocked'],
            ],
        ], $classifier->classifyPlaneWithNearMiss('synthetic-plane', 'synthetic blocked'));

        $this->assertSame([
            ['category' => 'blocked-a', 'reason' => 'keyword:synthetic'],
            [
                ['category' => 'blocked-b', 'reason' => 'runner-up:synthetic'],
                ['category' => 'blocked-c', 'reason' => 'runner-up:synthetic'],
            ],
        ], $classifier->classifyPlaneWithNearMiss('synthetic-plane', 'synthetic'));

        $this->assertSame([
            null,
            [
                ['category' => 'blocked-a', 'reason' => 'negation:blocked'],
                ['category' => 'blocked-b', 'reason' => 'negation:blocked'],
            ],
        ], $classifier->classifyPlaneWithNearMiss('all-blocked-plane', 'synthetic blocked'));

        $this->assertSame([null, []], $classifier->classifyPlaneWithNearMiss('synthetic-plane', 'other'));
    }
}
