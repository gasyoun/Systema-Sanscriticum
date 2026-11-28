<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use App\Services\Content\CoursePostCompletenessCheck;
use App\Services\Content\PostFormatter;
use PHPUnit\Framework\TestCase;

/**
 * D29 (28-11-2026, MG): у преподавателя без страницы на samskrte.ru имя ведёт
 * на его страницу на samskrtam.ru — и только на страницу из списка гейта.
 */
class CoursePostCompletenessAnchorTest extends TestCase
{
    public function test_the_listed_samskrtam_ru_page_is_a_teacher_anchor(): void
    {
        $check = new CoursePostCompletenessCheck;

        foreach (['https://samskrtam.ru/marcis-gasuns', 'https://samskrtam.ru/marcis-gasuns/'] as $anchor) {
            $this->assertSame([], $check->check('', self::post($anchor))['defects'], $anchor);
        }
        $this->assertSame([], $check->check('', self::post('https://samskrte.ru/prepodavately/leonov-maksim'))['defects'], 'samskrte.ru остаётся каноническим адресом (D3/D4)');
    }

    public function test_no_other_samskrtam_ru_page_is_a_teacher_anchor(): void
    {
        $check = new CoursePostCompletenessCheck;

        foreach (['https://samskrtam.ru/katalog-kursov', 'https://samskrtam.ru/marcis-gasuns-2/'] as $anchor) {
            $this->assertSame(['C7'], self::codes($check->check('', self::post($anchor))['defects']), $anchor);
        }
    }

    public function test_the_anchor_is_seen_in_the_raw_html_href(): void
    {
        $check = new CoursePostCompletenessCheck;
        $html = str_replace('Преподаватель курса — Марцис Гасунс,', 'Преподаватель курса — <a href="https://samskrtam.ru/marcis-gasuns/">Марцис Гасунс</a>,', self::post(''));

        // Без сырого HTML якорь невидим — пост был бы удержан.
        $this->assertSame(['C7'], self::codes($check->check('', self::post(''))['defects']));

        $r = $check->check('', PostFormatter::toPlain($html), $html);
        $this->assertSame([], $r['defects']);
    }

    /** Каноничный пост серии; адрес страницы преподавателя — параметр. */
    private static function post(string $teacherPage): string
    {
        return "🪤 ЛОВУШКА · КИМ — НЕ ВСЕГДА «ЧТО»\n\n"
            ."В учебном упражнении попалась фраза о том, что глаза — под бровями.\n\n"
            ."Преподаватель курса — Марцис Гасунс, к. ф. н.\n\n"
            ."Курс «Грамматика по Кочергиной» (группа 63) идёт с октября по февраль — 2026–2027 годы.\n\n"
            .($teacherPage === '' ? '' : "Страница преподавателя: {$teacherPage}\n\n")
            .'#ловушка #санскрит #языкознание #гасунс #грамматика_по_кочергиной';
    }

    /** @param  list<string>  $lines */
    private static function codes(array $lines): array
    {
        return array_map(static fn (string $line): string => explode(' ', $line)[0], $lines);
    }
}
