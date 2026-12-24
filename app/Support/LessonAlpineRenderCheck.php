<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMXPath;
use Throwable;

/**
 * H6201: rendered-DOM чек Alpine-состояния student lesson.
 *
 * Инцидент 23–24-12-2026 (docs/INCIDENT_LESSON_PLAYER_ALPINE_XDATA_23-24-12-2026.md):
 * raw `"` внутри double-quoted `x-data="..."` закрывал HTML-атрибут раньше
 * времени — Alpine не маунтился, JS становился видимым текстом над мёртвым
 * плеером, а HTTP-200 smoke-проверки оставались зелёными, потому что
 * серверные проверки не видят клиентскую порчу HTML/DOM.
 *
 * Чекер парсит отданный HTML как браузер: значение атрибута x-data у
 * контейнера урока должно распарситься ЦЕЛИКОМ (содержать начальное
 * состояние — минимум seekTo(sec) и resumePlayback()), а видимый текст
 * страницы не должен содержать утечки JS. Возвращает null на живой
 * странице и строку-описание поломки для probe-находки.
 */
class LessonAlpineRenderCheck
{
    /**
     * Нейлы полного начального состояния Alpine-компонента урока. Сознательно
     * синхронизированы с tests/Feature/Student/LessonPlayerXDataAttributeTest:
     * переименование методов должно ломать оба детекта одновременно и чиниться
     * одним коммитом.
     */
    private const REQUIRED_STATE = ['seekTo(sec)', 'resumePlayback()'];

    public static function check(string $html): ?string
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (Throwable) {
            return 'lesson rendered-DOM: HTML не распарсился — страница не является student lesson';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $scope = (new DOMXPath($document))->query('//*[@data-lesson-ai-scope]');
        if ($scope->count() !== 1) {
            return 'lesson rendered-DOM: контейнер data-lesson-ai-scope не найден ('.$scope->count().') — отдаётся не страница student lesson';
        }

        // HTML-парсер закрывает double-quoted атрибут на первой `"` — как и
        // браузер. Если x-data оборван, распарсенное значение теряет хвост
        // начального состояния.
        $xData = $scope->item(0)->getAttribute('x-data');
        if ($xData === '') {
            return 'lesson rendered-DOM: x-data контейнера урока ПУСТ — атрибут оборвался до состояния компонента (класс инцидента 23-24-12: raw " внутри x-data)';
        }
        foreach (self::REQUIRED_STATE as $needle) {
            if (! str_contains($xData, $needle)) {
                return 'lesson rendered-DOM: в распарсенном x-data нет '.$needle.' — атрибут оборван, Alpine не получит полный initial state (см. docs/INCIDENT_LESSON_PLAYER_ALPINE_XDATA_23-24-12-2026.md)';
            }
        }

        $visible = '';
        foreach ((new DOMXPath($document))->query('//body//text()[not(ancestor::script) and not(ancestor::style)]') ?: [] as $node) {
            $visible .= $node->textContent.' ';
        }
        if (str_contains($visible, 'seekTo(')) {
            return 'lesson rendered-DOM: seekTo( утёк в видимый текст страницы — Alpine не маунтится, студенты видят JS над мёртвым плеером (класс инцидента 23-24-12)';
        }

        return null;
    }
}
