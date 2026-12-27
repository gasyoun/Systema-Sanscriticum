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
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }

        return preg_match('#^https?://#i', $path) !== 1;
    }

    public static function canServeAsLessonFile(string $path): bool
    {
        if (! self::isSafe($path) || BuhlerPupilSupplements::isReservedStoredPath($path)) {
            return false;
        }

        return ! str_starts_with($path, 'homework/')
            && ! str_starts_with($path, 'transcripts/');
    }

    public static function canServeAsTranscript(string $path): bool
    {
        if (! self::isSafe($path) || BuhlerPupilSupplements::isReservedStoredPath($path)) {
            return false;
        }

        return str_starts_with($path, 'transcripts/');
    }
}
