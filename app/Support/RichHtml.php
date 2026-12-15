<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Sanitize teacher/admin Tiptap HTML before `{!! !!}` (H2896 residual #8).
 *
 * Uses the already-locked `symfony/html-sanitizer` (Laravel 13). Safe elements
 * only: no script, no event handlers, no javascript: URLs. Relative /storage
 * media and http(s) links stay — that is what the Tiptap `simple` profile writes.
 */
final class RichHtml
{
    public static function sanitize(?string $html): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }

        return self::sanitizer()->sanitize($html);
    }

    /**
     * Тело урока: тот же безопасный профиль, но с инлайновыми style —
     * авторская вёрстка этапов (шапки, карточки практики, акшары) живёт
     * на inline-стилях, т.к. классы из БД не попадают в Tailwind-бандл.
     *
     * Лимит длины поднят: у Symfony HtmlSanitizer по умолчанию
     * `maxInputLength = 20 000` байт, и всё сверх этого он МОЛЧА обрезает
     * через substr — вместе с незакрытыми тегами. Для тела урока это не
     * защита, а потеря контента: подробный разбор занятия (маршрут, темы,
     * таблица вердиктов) легко перебирает 20 КБ, и студент получает
     * половину страницы без единой ошибки в логах. Колонка `content_html` —
     * TEXT (64 КБ), так что потолок задаёт именно санитайзер.
     * Колонка в байтах UTF-8: 64 КБ TEXT ≈ 32 000 кириллических знаков.
     */
    private const BODY_MAX_BYTES = 60_000;

    public static function sanitizeBody(?string $html): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }

        $config = (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowAttribute('style', '*')
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowMediaSchemes(['https', 'http'])
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->withMaxInputLength(self::BODY_MAX_BYTES);

        return (new HtmlSanitizer($config))->sanitize($html);
    }

    private static function sanitizer(): HtmlSanitizer
    {
        $config = (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowMediaSchemes(['https', 'http'])
            ->allowRelativeLinks()
            ->allowRelativeMedias();

        return new HtmlSanitizer($config);
    }
}
