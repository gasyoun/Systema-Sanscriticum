<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Course;
use App\Models\LandingPage;
use Awcodes\Curator\Models\Media;
use Illuminate\Support\Facades\Storage;

final class ShareImage
{
    public static function course(Course $course): ?string
    {
        $course->loadMissing(['designAssets' => fn ($q) => $q->whereIn('format', ['16:9', '4:3'])->where('disk', 'public')]);

        return $course->designAssets->firstWhere('format', '16:9')?->imageUrl() ?? $course->catalogBadgeUrl();
    }

    public static function landing(?LandingPage $page): ?string
    {
        // Only the editor's main image, never an arbitrary photo from a builder block.
        $image = $page?->image_path;
        if (is_numeric($image)) {
            return Media::find($image)?->url;
        }

        return is_string($image) && filled($image) ? Storage::disk('public')->url($image) : null;
    }

    /** Only inspect local public files. Missing uploads must not leave a broken card. */
    public static function resolve(?string $url): array
    {
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        if (preg_match('~^/(storage|images)/(.+\.(?:png|jpe?g|webp))$~iD', $path, $parts)
            && ! str_contains($path, '..') && ! str_contains($path, '\\')) {
            $file = $parts[1] === 'storage' ? Storage::disk('public')->path($parts[2]) : public_path($path);
            $size = is_file($file) ? @getimagesize($file) : false;
            if ($size && $size[0] >= 200 && $size[1] >= 200 && filesize($file) < 5 * 1024 * 1024) {
                return [asset($path), $size[0], $size[1], $size['mime']];
            }
        }

        return [asset('images/og-main-preview.jpg'), 1424, 752, 'image/jpeg'];
    }
}
