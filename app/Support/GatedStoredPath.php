<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Stored lesson files are served by path. A path with `..` or a backslash can
 * leave the intended directory, so download gates refuse it.
 */
final class GatedStoredPath
{
    public static function isSafe(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }

        return preg_match('#^https?://#i', $path) !== 1;
    }
}
