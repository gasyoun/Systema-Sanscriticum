<?php

declare(strict_types=1);

namespace Tests\Unit;

use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class WorktreeAutoloadCheckTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function autoloadCases(): array
    {
        return [
            'class from current tree' => ['local', 0],
            'class from sibling with the same path prefix' => ['foreign', 1],
            'class not mapped' => ['missing', 1],
            'php exits zero before verification' => ['empty', 1],
        ];
    }

    #[DataProvider('autoloadCases')]
    public function test_bootstrap_requires_a_verified_local_composer_class(string $variant, int $exitCode): void
    {
        $finder = new ExecutableFinder;
        $pwsh = $finder->find('pwsh');
        $git = $finder->find('git');

        if ($pwsh === null || $git === null || $finder->find('php') === null) {
            $this->markTestSkipped('The worktree bootstrap requires pwsh, git and php on PATH.');
        }

        $files = new Filesystem;
        $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'systema worktree check '.bin2hex(random_bytes(8));
        $tree = $tmp.DIRECTORY_SEPARATOR.'worktree';
        $sibling = $tree.' sibling';
        $project = dirname(__DIR__, 2);

        try {
            $files->ensureDirectoryExists($tree.'/scripts');
            $files->ensureDirectoryExists($tree.'/vendor/composer');
            $files->ensureDirectoryExists($tree.'/app/Providers');
            $files->ensureDirectoryExists($sibling.'/app/Providers');
            $files->put($tree.'/.env', "APP_KEY=worktree-fixture\n");

            (new Process([$git, '-c', 'init.templateDir=', 'init', '--quiet', $tree]))->mustRun();
            $files->copy($project.'/scripts/worktree_bootstrap.ps1', $tree.'/scripts/worktree_bootstrap.ps1');
            $files->copy($project.'/scripts/verify_worktree_autoload.php', $tree.'/scripts/verify_worktree_autoload.php');

            $classLoader = (new ReflectionClass(ClassLoader::class))->getFileName();
            $this->assertIsString($classLoader);
            $files->copy($classLoader, $tree.'/vendor/composer/ClassLoader.php');

            $provider = '<?php namespace App\\Providers; class AppServiceProvider {}';
            $files->put($tree.'/app/Providers/AppServiceProvider.php', $provider);
            $files->put($sibling.'/app/Providers/AppServiceProvider.php', $provider);

            $class = 'App\\Providers\\AppServiceProvider';
            $classmap = match ($variant) {
                'local' => [$class => $tree.'/app/Providers/AppServiceProvider.php'],
                'foreign' => [$class => $sibling.'/app/Providers/AppServiceProvider.php'],
                default => [],
            };

            $autoload = <<<'PHP'
                <?php
                require __DIR__.'/composer/ClassLoader.php';
                $loader = new Composer\Autoload\ClassLoader;
                PHP;
            $autoload .= "\n".'$loader->addClassMap('.var_export($classmap, true).");\n";
            $autoload .= '$loader->register();'."\n";
            $files->put($tree.'/vendor/autoload.php', $variant === 'empty' ? '<?php exit(0);' : $autoload);

            $bootstrap = new Process([$pwsh, '-NoProfile', '-NonInteractive', '-File', $tree.'/scripts/worktree_bootstrap.ps1'], $tmp);
            $bootstrap->run();
            $output = $bootstrap->getOutput().$bootstrap->getErrorOutput();

            $this->assertSame($exitCode, $bootstrap->getExitCode(), $output);
            if ($exitCode !== 0) {
                $this->assertStringContainsString('AppServiceProvider', $output);
            }
        } finally {
            $files->deleteDirectory($tmp);
        }
    }
}
