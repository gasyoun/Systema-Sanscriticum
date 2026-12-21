<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Resolve archive inputs inside their allowed storage roots.
 *
 * H2896 residual #9: CourseMaterialsArchiver used to call
 * Storage::disk('public')->path($relative) with no jail. ZIP downloads and
 * ZIP attachments stay allowed; only `..` / absolute / symlink-out paths are
 * refused.
 */
final class PublicDiskPath
{
    private const LESSON_MATERIALS_DIRECTORY = 'lesson-materials';

    public static function absoluteFile(?string $relativePath): ?string
    {
        return self::resolveFile(self::normalizeRelativePath($relativePath), 'public');
    }

    public static function isPrivateLessonMaterial(?string $relativePath): bool
    {
        return str_starts_with(
            self::normalizeRelativePath($relativePath),
            self::LESSON_MATERIALS_DIRECTORY.'/',
        );
    }

    public static function absolutePrivateLessonMaterialFile(?string $relativePath): ?string
    {
        if (! self::isPrivateLessonMaterial($relativePath)) {
            return null;
        }

        return self::resolveFile(
            self::normalizeRelativePath($relativePath),
            'local',
            self::LESSON_MATERIALS_DIRECTORY,
        );
    }

    private static function normalizeRelativePath(?string $relativePath): string
    {
        return str_replace('\\', '/', trim((string) $relativePath));
    }

    private static function resolveFile(string $relativePath, string $disk, ?string $directory = null): ?string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }
        if (str_contains($relativePath, '..')) {
            return null;
        }
        if (preg_match('#^(?:[a-zA-Z]:)?/#', $relativePath) === 1) {
            return null;
        }

        $storage = Storage::disk($disk);
        $root = realpath($storage->path(''));
        if ($root === false) {
            return null;
        }

        $resolved = realpath($storage->path($relativePath));
        if ($resolved === false || ! is_file($resolved)) {
            return null;
        }
        $allowedRoot = $directory === null ? $root : $root.DIRECTORY_SEPARATOR.$directory;
        if (! self::isInside($resolved, $allowedRoot)) {
            return null;
        }

        return $resolved;
    }

    private static function isInside(string $path, string $root): bool
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $root = strtolower($root);
        }

        return $path === $root || str_starts_with($path, $root.'/');
    }
}
