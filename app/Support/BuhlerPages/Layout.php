<?php

declare(strict_types=1);

namespace App\Support\BuhlerPages;

/**
 * Общая оболочка страницы занятия Бюлера.
 *
 * Вёрстка живёт на inline-стилях: классы Tailwind из БД не попадают в
 * собранный бандл, поэтому карточки, таблица вердиктов и бейджи несут
 * собственные style-атрибуты. Тело санитизируется RichHtml::sanitizeBody()
 * при записи в `lessons.content_html` — safe-элементы плюс style на любом
 * элементе.
 *
 * Содержание каждой страницы — в отдельном классе (LessonXxx, LessonXxxi),
 * чтобы один файл не разрастался до размера, который невозможно ревьюить.
 */
final class Layout
{
    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $route  [подпись, локус, зачем]
     * @param  list<array<string, mixed>>  $topics
     * @param  list<array{0: string, 1: string, 2: string}>  $claims  [id, вердикт, текст]
     * @param  array<string, string>|null  $overstated
     * @param  list<string>  $gaps
     */
    public static function page(
        string $eyebrow,
        string $title,
        string $lead,
        array $route,
        array $topics,
        array $claims,
        ?array $overstated,
        array $gaps,
    ): string {
        $html = '<div style="font-family:\'Nunito\',system-ui,sans-serif;color:#1A1A1A;">';
        $html .= self::header($eyebrow, $title, $lead);
        $html .= self::route($route);
        $html .= self::topics($topics);
        $html .= self::claims($claims);
        $html .= self::overstated($overstated);
        $html .= self::gaps($gaps);
        $html .= self::footer();

        return $html.'</div>';
    }

    private static function header(string $eyebrow, string $title, string $lead): string
    {
        return '<div style="border-radius:24px;padding:28px 26px;background:linear-gradient(135deg,#F7F3EA,#FFF9F0);border:1px solid #EDE3D2;">'
            .'<div style="font-size:11px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#A8874F;">'
            .self::e($eyebrow).'</div>'
            .'<h2 style="margin:8px 0 10px;font-size:26px;line-height:1.25;font-weight:800;">'.$title.'</h2>'
            .'<p style="margin:0;font-size:15px;line-height:1.65;color:#4A453D;">'.$lead.'</p>'
            .'</div>';
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $route
     */
    private static function route(array $route): string
    {
        $html = '<h3 style="margin:30px 0 6px;font-size:18px;font-weight:800;">Маршрут чтения</h3>'
            .'<p style="margin:0 0 14px;font-size:14px;color:#6B655C;">Десять шагов от школьного правила к механизму. '
            .'Идти по порядку — каждый шаг отвечает на вопрос, который оставил предыдущий.</p>'
            .'<ol style="margin:0;padding-left:0;list-style:none;">';

        foreach ($route as $i => $step) {
            $html .= '<li style="position:relative;padding:10px 0 10px 40px;border-bottom:1px dashed #E7E0D3;">'
                .'<span style="position:absolute;left:0;top:9px;width:24px;height:24px;border-radius:8px;'
                .'background:#A8874F;color:#fff;font-size:12px;font-weight:800;display:inline-flex;'
                .'align-items:center;justify-content:center;">'.($i + 1).'</span>'
                .'<strong style="font-size:14px;">'.self::e($step[0]).'</strong>'
                .'<span style="font-size:12px;color:#9A9184;"> · <code style="font-size:11px;">'
                .self::e($step[1]).'</code></span>'
                .'<div style="font-size:13px;color:#6B655C;line-height:1.5;margin-top:2px;">'
                .self::e($step[2]).'</div>'
                .'</li>';
        }

        return $html.'</ol>';
    }

    /**
     * @param  list<array<string, mixed>>  $topics
     */
    private static function topics(array $topics): string
    {
        $html = '<h3 style="margin:32px 0 14px;font-size:18px;font-weight:800;">Разбор по темам</h3>';

        foreach ($topics as $t) {
            $html .= '<div style="margin:0 0 16px;padding:18px 20px;border-radius:18px;background:#fff;border:1px solid #ECE6DA;">'
                .'<div style="display:flex;gap:10px;align-items:baseline;margin-bottom:8px;">'
                .'<span style="font-size:11px;font-weight:800;color:#A8874F;letter-spacing:.08em;">ТЕМА '
                .self::e((string) $t['n']).'</span>'
                .'<strong style="font-size:16px;line-height:1.35;">'.$t['title'].'</strong>'
                .'</div>'
                .'<p style="margin:0 0 10px;font-size:14px;line-height:1.7;color:#3D3931;">'.$t['body'].'</p>';

            if (! empty($t['examples'])) {
                $html .= '<div style="display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px;">';
                foreach ($t['examples'] as $ex) {
                    $html .= '<span style="font-size:13px;padding:3px 9px;border-radius:8px;background:#F6F1E6;'
                        .'border:1px solid #EAE0CC;color:#5B4B2E;font-style:italic;">'.self::e($ex).'</span>';
                }
                $html .= '</div>';
            }

            if (! empty($t['note'])) {
                $html .= '<div style="font-size:13px;line-height:1.6;color:#6B655C;padding-left:12px;'
                    .'border-left:3px solid #E3D6BC;">'.$t['note'].'</div>';
            }

            $html .= '</div>';
        }

        return $html;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $claims
     */
    private static function claims(array $claims): string
    {
        $html = '<h3 style="margin:32px 0 6px;font-size:18px;font-weight:800;">Проверка утверждений учебника</h3>'
            .'<p style="margin:0 0 14px;font-size:14px;color:#6B655C;">Каждое правило Бюлера сверено с '
            .'Пāṇini, Уитни и живыми формами. Вердикт печатается как есть — включая случаи, где учебник неправ.</p>'
            .'<div style="border-radius:16px;overflow:hidden;border:1px solid #ECE6DA;">'
            .'<table style="width:100%;border-collapse:collapse;font-size:13px;"><thead>'
            .'<tr style="background:#F7F3EA;">';

        foreach (['Клейм', 'Вердикт', 'Утверждение'] as $th) {
            $wrap = $th === 'Утверждение' ? 'overflow-wrap:anywhere;' : '';
            $html .= '<th style="text-align:left;padding:9px 12px;font-size:11px;letter-spacing:.06em;'
                .'text-transform:uppercase;color:#8C8375;'.$wrap.'">'.$th.'</th>';
        }

        $html .= '</tr></thead><tbody>';

        foreach ($claims as $c) {
            $isOver = $c[1] !== 'TRUE';
            $badge = $isOver ? 'background:#B45309;color:#fff;' : 'background:#E7F3E9;color:#1F6B33;';
            $html .= '<tr style="background:'.($isOver ? '#FFF6E8' : '#fff').';border-top:1px solid #F1EBDD;">'
                .'<td style="padding:9px 12px;font-weight:800;white-space:nowrap;">'.self::e($c[0]).'</td>'
                .'<td style="padding:9px 12px;"><span style="font-size:10px;font-weight:800;letter-spacing:.06em;'
                .'padding:2px 7px;border-radius:6px;'.$badge.'">'.self::e($c[1]).'</span></td>'
                .'<td style="padding:9px 12px;line-height:1.55;color:#3D3931;overflow-wrap:anywhere;">'.$c[2].'</td>'
                .'</tr>';
        }

        return $html.'</tbody></table></div>';
    }

    /**
     * @param  array<string, string>|null  $overstated
     */
    private static function overstated(?array $overstated): string
    {
        if ($overstated === null) {
            return '';
        }

        return '<div style="margin:18px 0 0;padding:20px 22px;border-radius:18px;background:#FFF9EF;'
            .'border:1px solid #F0DCB8;">'
            .'<div style="font-size:11px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;'
            .'color:#B45309;margin-bottom:6px;">Отдельный разбор · '.self::e($overstated['id']).' · OVERSTATED</div>'
            .'<blockquote style="margin:0 0 12px;padding-left:14px;border-left:3px solid #E5C79A;'
            .'font-size:14px;line-height:1.65;color:#5B4B2E;font-style:italic;">'.$overstated['quote'].'</blockquote>'
            .'<p style="margin:0 0 10px;font-size:14px;line-height:1.65;"><strong>Что не так:</strong> '
            .$overstated['what'].'</p>'
            .'<p style="margin:0 0 12px;font-size:14px;line-height:1.65;"><strong>Почему:</strong> '
            .$overstated['why'].'</p>'
            .'<p style="margin:0;font-size:13px;line-height:1.6;color:#8A6A33;">'.$overstated['verdict'].'</p>'
            .'</div>';
    }

    /**
     * @param  list<string>  $gaps
     */
    private static function gaps(array $gaps): string
    {
        $html = '<h3 style="margin:32px 0 6px;font-size:18px;font-weight:800;">Чего здесь нет</h3>'
            .'<p style="margin:0 0 12px;font-size:14px;color:#6B655C;">Лакуна называется лакуной: пустая клетка '
            .'выглядит как «всё покрыто», и это неправда.</p>'
            .'<ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.7;color:#4A453D;">';

        foreach ($gaps as $g) {
            $html .= '<li style="margin-bottom:6px;">'.$g.'</li>';
        }

        return $html.'</ul>';
    }

    private static function footer(): string
    {
        return '<p style="margin:26px 0 0;padding-top:14px;border-top:1px solid #ECE6DA;font-size:12px;'
            .'line-height:1.6;color:#9A9184;">Источник: SanskritGrammar — <code>LessonConcordance/topics.yml</code>, '
            .'<code>BuhlerLeitfaden_1923/claims.yml</code>. Нумерация строк по изданию 1923 г.; локусы в маршруте — '
            .'те же ключи, что в поурочном конкордансе.</p>';
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
