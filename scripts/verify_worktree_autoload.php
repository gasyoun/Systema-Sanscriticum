<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;

// #713: inspect the class Composer actually loads. A physical vendor copy can
// still carry stale absolute classmap paths, and realpath('app') only sees cwd.
$root = dirname(__DIR__);
$expected = $root.DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR, ['app', 'Providers', 'AppServiceProvider.php']);

try {
    $autoload = $root.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
    if (is_file($autoload) === false) {
        throw new RuntimeException('vendor/autoload.php is missing.');
    }

    require $autoload;
    $filename = (new ReflectionClass(AppServiceProvider::class))->getFileName();
    $actual = is_string($filename) && $filename !== '' ? realpath($filename) : false;

    $sameFile = $actual !== false && (PHP_OS_FAMILY === 'Windows'
        ? strcasecmp($actual, $expected) === 0
        : $actual === $expected);

    if ($sameFile === false) {
        throw new RuntimeException('Expected '.$expected.'; Composer resolved '.($actual === false ? '(no file)' : $actual).'.');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'AppServiceProvider autoload check failed: '.$exception->getMessage().PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'WORKTREE_AUTOLOAD_OK'.PHP_EOL);
