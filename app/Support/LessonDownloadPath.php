<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Membership\BuhlerPupilSupplements;

/**
 * Lesson downloads trust the path stored on the lesson. A listed path must
 * stay inside the lesson file stores: student homework and lecture transcripts
 * are served by their own routes.
 */
final class LessonDownloadPath
{
    public static function isSafe(string $path): bool
    {
        return self::canonical($path) !== null;
    }

    /**
     * Stored paths are checked and opened as the same collapsed string.
     * `.` and empty segments are removed before the directory rule runs, so
     * `./homework/...` cannot pass a prefix check that the canonical path fails.
     */
    public static function canonical(?string $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        // Older lesson rows stored a leading slash or a Windows separator.
        // Keep that cleanup, then apply the same directory fence.
        $path = ltrim(trim(str_replace('\\', '/', $path)), '/');
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }
        if (str_contains($path, '..') || preg_match('#^https?://#i', $path) === 1) {
            return null;
        }

        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return null;
            }
            $parts[] = $segment;
        }

        if ($parts === []) {
            return null;
        }

        return implode('/', $parts);
    }

    public static function lessonFilePath(?string $path): ?string
    {
        $canonical = self::canonical($path);
        if ($canonical === null || BuhlerPupilSupplements::isReservedStoredPath($canonical)) {
            return null;
        }
        if (str_starts_with($canonical, 'homework/') || str_starts_with($canonical, 'transcripts/')) {
            return null;
        }

        return $canonical;
    }

    public static function transcriptPath(?string $path): ?string
    {
        $canonical = self::canonical($path);
        if ($canonical === null || BuhlerPupilSupplements::isReservedStoredPath($canonical)) {
            return null;
        }

        return str_starts_with($canonical, 'transcripts/') ? $canonical : null;
    }

    public static function canServeAsLessonFile(string $path): bool
    {
        return self::lessonFilePath($path) !== null;
    }

    public static function canServeAsTranscript(string $path): bool
    {
        return self::transcriptPath($path) !== null;
    }
}
