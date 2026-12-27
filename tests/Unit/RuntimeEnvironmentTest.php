<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

final class RuntimeEnvironmentTest extends TestCase
{
    public function test_runtime_reads_cached_config_instead_of_env(): void
    {
        $root = dirname(__DIR__, 2);
        $files = Finder::create()->files()->name('*.php')
            ->in([$root.'/app', $root.'/routes', $root.'/bootstrap'])->exclude('cache');
        $violations = [];
        foreach ($files as $file) {
            $source = $file->getContents();
            if (stripos($source, 'env') === false) {
                continue;
            }

            $previous = null;
            $candidate = null;
            foreach (PhpToken::tokenize($source) as $token) {
                if ($token->isIgnorable()) {
                    continue;
                }
                if ($candidate !== null && $token->text === '(') {
                    $violations[] = $file->getPathname().':'.$candidate;
                }
                $candidate = $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                    && strtolower(ltrim($token->text, '\\')) === 'env'
                    && ! $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])
                    ? $token->line : null;
                $previous = $token;
            }
        }

        self::assertSame([], $violations, 'Move env() reads to config/');
    }
}
