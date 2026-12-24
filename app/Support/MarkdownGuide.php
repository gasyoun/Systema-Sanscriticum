<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Normalizer\TextNormalizerInterface;

/**
 * Рендер закоммиченного Markdown-гида в HTML (H3212).
 *
 * Путь — константа вызывающего кода, никогда не из запроса: вывод
 * вставляется неэкранированным. TeacherGuide в волне 1 на этот класс
 * не переводится.
 */
final class MarkdownGuide
{
    public const SCREENSHOT_BASE = 'https://raw.githubusercontent.com/gasyoun/Systema-Sanscriticum/main/docs/screenshots/';

    /**
     * @param  string|null  $screenshotBase  База src картинок. Null — raw GitHub
     *                                       (студент/куратор). Для бухгалтера —
     *                                       защищённый маршрут со storage.
     * @param  string  $screenshotPrefix  Что вырезаем из src Markdown (хвост
     *                                    после этого префикса остаётся).
     */
    public static function html(
        string $relativeSource,
        ?string $screenshotBase = null,
        string $screenshotPrefix = 'screenshots/',
    ): ?string {
        $path = base_path($relativeSource);

        if (! is_file($path)) {
            return null;
        }

        $markdown = file_get_contents($path);

        if ($markdown === false || trim($markdown) === '') {
            return null;
        }

        return self::resolveScreenshots(
            Str::markdown($markdown, self::headingOptions(), [new HeadingPermalinkExtension]),
            $screenshotBase,
            $screenshotPrefix,
        );
    }

    /** @return array<string, mixed> */
    public static function headingOptions(bool $defaultSlugNormalizer = false): array
    {
        $options = [
            'heading_permalink' => [
                'apply_id_to_heading' => true,
                'id_prefix' => '',
                'insert' => 'none',
            ],
        ];

        if (! $defaultSlugNormalizer) {
            $options['slug_normalizer'] = [
                'instance' => new class implements TextNormalizerInterface
                {
                    public function normalize(string $text, array $context = []): string
                    {
                        return MarkdownGuide::headingSlug($text, $context);
                    }
                },
            ];
        }

        return $options;
    }

    public static function headingSlug(string $text, array $context = []): string
    {
        $slug = mb_strtolower(trim(($context['prefix'] ?? '').$text), 'UTF-8');
        $slug = preg_replace('/\s+/u', '-', $slug) ?? $slug;
        // Existing guide fragments keep Cyrillic and numbers such as ½.
        $slug = preg_replace('/[^\p{L}\p{N}\p{M}_-]+/u', '', $slug) ?? $slug;
        $slug = $slug !== '' ? $slug : 'section';
        $length = $context['length'] ?? 0;

        return $length > 0 ? mb_substr($slug, 0, $length, 'UTF-8') : $slug;
    }

    private static function resolveScreenshots(
        string $html,
        ?string $screenshotBase,
        string $screenshotPrefix,
    ): string {
        $base = $screenshotBase ?? self::SCREENSHOT_BASE;
        $quoted = preg_quote($screenshotPrefix, '#');

        return (string) preg_replace(
            '#(<img[^>]+src=")'.$quoted.'#i',
            '$1'.$base,
            $html
        );
    }
}
