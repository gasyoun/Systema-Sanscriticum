<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\BuhlerPages\LessonXxx;
use App\Support\BuhlerPages\LessonXxxi;

/**
 * Реестр русских страниц занятий курса Бюлера (XXX «Инфинитив и герундив»,
 * XXXI «Числительные») — тело урока для `lessons.content_html`.
 *
 * Источник содержания — SanskritGrammar, закоммиченный в `origin/main`
 * (`LessonConcordance/topics.yml`, `BuhlerLeitfaden_1923/claims.yml`):
 * маршрут чтения, темы с локусами, вердикты клеймов, корпусные числа и
 * честные лакуны. Здесь — только подача для студента: те же факты, те же
 * локусы, без изменения вердиктов.
 *
 * Три правила, которые страница соблюдает:
 *  1. Вердикт клейма печатается как есть. HB-244 — OVERSTATED, и студент
 *     видит это, а не сглаженное «в основном верно».
 *  2. Локус даётся ссылкой на источник, а не пересказом «у Бюлера сказано».
 *  3. Лакуна называется лакуной. Где у Бюлера нет темы (Зализняк-1975 о
 *     числительных, DCS в уроке XXX), там стоит «нет», а не пустая клетка.
 *
 * Само содержание разнесено по классам: общая оболочка — {@see BuhlerPages\Layout},
 * уроки — {@see LessonXxx} и {@see LessonXxxi}. Этот класс только собирает их
 * в реестр, который читает сидер.
 */
final class BuhlerLessonPages
{
    /**
     * Слаг курса Бюлера — берём из канонического реестра флагманов, а не
     * копируем строку руками: в исходной версии здесь было `gramatika...`
     * (одна m) против настоящего `grammatika...` (две), и сидер молча
     * пропускал бы все страницы на проде, где курс не находится по такому
     * слагу. Тест в BuhlerLessonPagesSeederTest фиксирует равенство.
     */
    public const COURSE_SLUG = FlagshipLanding::SMOKE_SLUGS['buhler'];

    /**
     * Страницы занятий в порядке показа.
     *
     * `title` — то, что видит студент в навигации кабинета; оно же ключ
     * идемпотентности сидера (`course_id` + `title`).
     *
     * @return list<array{title: string, topic: string, block: int, html: string}>
     */
    public static function pages(): array
    {
        return [
            [
                'title' => 'Урок XXX — Инфинитив и причастие долженствования',
                'topic' => 'Инфинитив на -tum (guṇa, aniṭ-список, i-вставка, veṭ-двойники) и герундив tavya / anīya / ya: ступени, предпоследние гласные, c/j → k/g.',
                'block' => 6,
                'html' => LessonXxx::html(),
            ],
            [
                'title' => 'Урок XXXI — Имена числительные',
                'topic' => 'Количественные 1–100 000, подростковые ряды, порядковые, склонение eka/dvi/tri/catur/pañcan/ṣaṣ/aṣṭan, счётные наречия и синтаксис 20+.',
                'block' => 7,
                'html' => LessonXxxi::html(),
            ],
        ];
    }
}
