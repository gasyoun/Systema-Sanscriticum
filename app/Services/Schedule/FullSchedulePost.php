<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Course;
use App\Models\Group;
use App\Models\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * H4328: полный пост расписания курса — точный формат MG (07-09-2026):
 *
 *   Расписание курса «Введение в индийскую философию»
 *   Еженедельно по субботам в 11:00 (по МСК)
 *
 *   Обзорное занятие (не в счет 16):
 *   28 февраля 2026 (суббота), 11:00
 *
 *   1-е занятие: 7 марта 2026 (суббота), 11:00
 *   2-е занятие: 14 марта 2026 (суббота), 11:00
 *   3-е занятие: 21 марта 2026 (суббота), 11:00
 *   4-е занятие: 28 марта 2026 (суббота), 11:00
 *
 *   5-е занятие: 4 апреля 2026 (суббота), 11:00
 *   ...
 *
 * Решения MG: ритм-строка выводится автоматически из расписания; обзорное —
 * опционально (is_overview-строка), когда его нет — пост начинается с
 * «1-е занятие» без пометок (первое может быть пробным, а пробного может
 * не быть вовсе — текст поста от этого не меняется). Единица поста —
 * ГРУППА (поток): расписания и чаты обучения живут на group.
 *
 * Метки занятий: когда у строк потока разные осмысленные титулы (курс
 * с программой — «Лекция 1. Классическая санкхья…»), меткой строки служит
 * титул без служебного тега «(#13, 08.09.26)»; однотипные титулы потока
 * («<курс> гр.55», «Занятие #N») оставляют позиционное «N-е занятие» —
 * иначе название курса повторялось бы в каждой строке.
 *
 * Даты форматируются вручную (родительный падеж месяца + именительный
 * день недели): app locale = en, а Carbon locale('ru')->translatedFormat('F')
 * даёт именительный «март», не «марта» — хардкод надёжнее ICU.
 */
final class FullSchedulePost
{
    /**
     * @param  string|null  $cadence  «Еженедельно по субботам в 11:00 (по МСК)»
     * @param  array{label: string, date: string}|null  $overview
     * @param  list<array{label: string, date: string}>  $lessons  метки; тема может содержать двоеточия — строка склеивается как «метка: дата»
     */
    private function __construct(
        public readonly string $title,
        public readonly ?string $cadence,
        public readonly ?array $overview,
        public readonly array $lessons,
        /** Сколько нумерованных занятий уже прошло (обзорное «не в счет»). */
        public readonly int $pastCount = 0,
        /** ['date' => string, 'key' => int|'overview'] последнего прошедшего, null — ничего не прошло. */
        public readonly ?array $lastPast = null,
    ) {}

    /**
     * Пост для потока группы. Null — у группы нет занятий.
     */
    public static function forGroup(Group $group, bool $groupSuffix = false): ?self
    {
        $sessions = Schedule::query()
            ->where('group_id', $group->id)
            ->orderBy('start')
            ->get();

        return self::compose($group->name, $sessions, $groupSuffix);
    }

    /**
     * Посты для курса — по одному на группу с расписанием (поток), суффикс
     * группы в заголовке только когда групп больше одной. Строки, висящие
     * на course_id без группы потока, идут отдельным постом-фолбэком.
     *
     * $titleMapper — показное название курса (MG 28-09-2026: единое
     * оформление /raspisanie, App\Support\ScheduleLabel::displayTitle).
     * Без него заголовок — сырой title курса (TG-посты, админка, витрина).
     *
     * @return list<self>
     */
    public static function forCourse(Course $course, ?callable $titleMapper = null): array
    {
        $groups = $course->groups;
        $multi = $groups->count() > 1;
        $groupIds = $groups->modelKeys();

        $sessionsByGroup = $groupIds === []
            ? collect()
            : Schedule::query()->whereIn('group_id', $groupIds)->orderBy('start')->get()->groupBy('group_id');

        $posts = [];
        $heading = $titleMapper !== null ? (string) $titleMapper($course->title) : $course->title;

        foreach ($groups as $group) {
            $sessions = $sessionsByGroup->get($group->id);
            if ($sessions === null) {
                continue;
            }

            // compose() reads the first session's group name for multi-stream posts.
            $sessions->first()->setRelation('group', $group);
            $post = self::compose($heading, $sessions, $multi);
            if ($post !== null) {
                $posts[] = $post;
            }
        }

        // A directly linked session is an orphan if its group is absent or not
        // attached to the course. Sessions already shown in a stream stay there.
        $orphans = Schedule::query()
            ->where('course_id', $course->id)
            ->when($groupIds !== [], fn ($query) => $query->where(
                fn ($q) => $q->whereNull('group_id')->orWhereNotIn('group_id', $groupIds)
            ))
            ->orderBy('start')
            ->get();
        if ($orphans->isNotEmpty()) {
            $post = self::compose($heading, $orphans, false);
            if ($post !== null) {
                $posts[] = $post;
            }
        }

        return $posts;
    }

    /**
     * @param  Collection<int, Schedule>  $sessions
     */
    private static function compose(string $courseTitle, Collection $sessions, bool $groupSuffix): ?self
    {
        if ($sessions->isEmpty()) {
            return null;
        }

        $title = 'Расписание курса «'.$courseTitle.'»'.($groupSuffix ? ' — группа '.$sessions->first()->group?->name : '');

        $overview = $sessions->firstWhere('is_overview', true);
        $lessons = $sessions->reject(fn (Schedule $s): bool => (bool) $s->is_overview)
            ->filter(fn (Schedule $s): bool => $s->start !== null)
            ->values();

        // H4387: занятие «прошло», когда его эффективный конец уже позади
        // (end ?? start + DEFAULT_DURATION_HOURS) — идущее сейчас занятие ещё
        // не «последнее прошедшее», это та же семантика, что у upcomingSchedules.
        $pastCount = 0;
        $lastPast = null;

        // Меткой строки служит тема занятия (титул без служебного тега серии
        // «(#13, 08.09.26)»), но только когда темы есть у БОЛЬШИНСТВА строк
        // потока и каждая по-своему — универсальный курс с программой
        // («Лекция N. …»). Метрика: доля строк с уникальным base'ом (цифры
        // вычищены). Однотипные титулы потока («<курс> гр.55», «Занятие #N»)
        // и «поток + одна служебная строка» дают долю ~0 — остаётся
        // позиционное «N-е занятие», а не повтор названия курса в каждой
        // строке. Границы эвристики: программы, различающиеся только
        // номерами («Глава 1» / «Глава 2»), остаются позиционными — осознанно.
        $topics = $lessons->map(fn (Schedule $s): ?string => self::topicOf($s->title));
        $normalized = $topics->map(fn (?string $topic): string => (string) preg_replace('/\d+/u', '', (string) $topic));
        $baseCounts = $normalized->countBy()->all();
        $singletons = $normalized->reject(fn (string $base): bool => ($baseCounts[$base] ?? 0) > 1)->count();
        $hasTopics = $singletons * 2 > $lessons->count();

        $lessonLines = $lessons->map(function (Schedule $s, int $i) use (&$pastCount, &$lastPast, $topics, $hasTopics): array {
            $isPast = self::isPast($s);
            if ($isPast) {
                $pastCount++;
                $lastPast = ['date' => self::formatDate($s->start), 'key' => $i];
            }

            $topic = $topics[$i];
            $isTopic = $hasTopics && $topic !== null && mb_strlen($topic) >= self::MIN_TOPIC_LENGTH;

            return [
                'label' => $isTopic ? (string) $topic : ($i + 1).'-е занятие',
                'date' => self::formatDate($s->start),
                'start' => $s->start->toIso8601String(),
                'is_past' => $isPast,
            ];
        })->all();

        $overviewData = null;
        if ($overview !== null && $overview->start !== null) {
            $isPast = self::isPast($overview);
            if ($isPast) {
                $lastPast = ['date' => self::formatDate($overview->start), 'key' => 'overview'];
            }

            $overviewData = [
                'label' => 'Обзорное занятие (не в счет '.$lessons->count().')',
                'date' => self::formatDate($overview->start),
                'start' => $overview->start->toIso8601String(),
                'is_past' => $isPast,
            ];
        }

        return new self(
            $title,
            self::cadenceLine($lessons),
            $overviewData,
            $lessonLines,
            $pastCount,
            $lastPast,
        );
    }

    /** Эффективный конец занятия (end ?? start + 2ч) уже в прошлом. */
    private static function isPast(Schedule $s): bool
    {
        return ($s->end ?? $s->start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS))->isPast();
    }

    /** Короче этого тема не считается — не подставляем мусорные метки строк. */
    private const MIN_TOPIC_LENGTH = 8;

    /**
     * Титул строки без служебного тега серии «(#13, 08.09.26)» (того самого,
     * что читает LessonSeriesInfo::number); null — после снятия тега пусто.
     */
    private static function topicOf(?string $title): ?string
    {
        if ($title === null) {
            return null;
        }

        $topic = trim((string) preg_replace('/\s*\(#\d+,\s*[^\)]*\)/u', ' ', $title));
        $topic = (string) preg_replace('/\s{2,}/u', ' ', $topic);
        // Ручной тег со скобкой внутри («(#1, 26.10.26 (МСК))») оставляет
        // висячую «)» — срезаем хвостовую после пробела (легитимная скобка
        // влита в слово — «(саткарьявада)» — не задевается).
        $topic = (string) preg_replace('/\s+\)$/u', '', $topic);

        return $topic === '' ? null : $topic;
    }

    /**
     * Есть ли в посте хоть одно непрошедшее занятие (H8897).
     *
     * «Прошло» — та же семантика, что у строк: эффективный конец
     * (end ?? start + DEFAULT_DURATION_HOURS) уже позади. Обзорное считается
     * наравне с занятиями: пока оно впереди, поток ещё идёт.
     */
    public function hasFutureLessons(): bool
    {
        foreach ($this->lessons as $lesson) {
            if (! $lesson['is_past']) {
                return true;
            }
        }

        return $this->overview !== null && ! $this->overview['is_past'];
    }

    /**
     * Сколько нумерованных занятий ещё впереди (обзорное не в счёт).
     * Нужен вехе финиша: «ближе к завершению» = осталось не больше 4.
     */
    public function remainingLessonCount(): int
    {
        return max(0, count($this->lessons) - $this->pastCount);
    }

    /** Момент первого занятия потока (обзорное тоже считается). */
    public function firstSessionStart(): ?Carbon
    {
        $first = $this->overview !== null ? Carbon::parse($this->overview['start']) : null;

        if ($this->lessons !== []) {
            $lessonStart = Carbon::parse($this->lessons[0]['start']);

            if ($first === null || $lessonStart->lt($first)) {
                $first = $lessonStart;
            }
        }

        return $first;
    }

    /** Первое занятие потока уже началось. */
    public function hasStarted(): bool
    {
        $first = $this->firstSessionStart();

        return $first !== null && $first->lte(now());
    }

    /** Строка-статус над списком: сколько прошло и каким было последнее. */
    private function statusLine(): ?string
    {
        if ($this->lastPast === null) {
            return null;
        }

        if ($this->pastCount > 0) {
            return 'Прошло занятий: '.$this->pastCount.' · последнее: '.$this->lastPast['date'];
        }

        return 'Последнее прошедшее: '.$this->lastPast['date'];
    }

    /** Текст поста без разметки (превью в админке, dry-run, тесты). */
    public function text(): string
    {
        $parts = [$this->title];

        if ($this->cadence !== null) {
            $parts[] = $this->cadence;
        }

        if ($this->overview !== null) {
            $parts[] = $this->overview['label'].":\n".$this->overview['date'];
        }

        $parts[] = $this->joinLessons("\n");

        return implode("\n\n", array_filter($parts, fn (string $p): bool => $p !== ''));
    }

    /**
     * Версия содержимого расписания для schedule_posts.schedule_hash.
     *
     * В отличие от telegramHtml(), не зависит от текущего времени: в полный
     * текст входят все занятия (в т.ч. прошедшие), а строки «Прошло занятий:
     * N» нет. Поэтому хэш меняется только при реальной правке расписания, а не
     * сам собой после каждого занятия.
     */
    public function scheduleVersionHash(): string
    {
        return hash('sha256', $this->text());
    }

    /**
     * Сколько будущих занятий несёт короткий вариант поста — «при изменении
     * давать следующие 4, не полное» (MG 13-12-2026).
     */
    public const NEXT_LESSONS = 4;

    /**
     * Telegram HTML — правка MG (08-09-2026): жирным только МЕТКА («1-е
     * занятие:», «Обзорное занятие (не в счет N):»), дата в строке — обычным.
     * Заголовок и ритм без жирного. Пустая строка после каждого 4-го.
     *
     * $futureLimit — короткий вариант: в список попадают только первые N
     * будущих занятий (MG 14-12-2026: полное расписание — только на вехах
     * старта и финиша, при корректировке в чат идёт блок из следующих
     * четырёх). Нумерация
     * занятий остаётся абсолютной, строка «Прошло занятий: N · последнее: …»
     * не меняется — пост по-прежнему читается как расписание, а не как обрывок.
     */
    public function telegramHtml(?int $futureLimit = null): string
    {
        return implode("\n", $this->telegramLines($futureLimit));
    }

    /**
     * HTML для сайта (страница курса, виджет, /raspisanie). Жирным — только
     * заголовок курса (fs-head) и метки занятий; ритм-строка — обычным (правка
     * MG 08-09-2026), идёт первой строкой блока расписания.
     *
     * H4387 (MG 08-09-2026): по умолчанию прошедшие занятия скрыты — над
     * списком строка «Прошло занятий: N · последнее: …» и кнопка раскрытия;
     * последнее прошедшее занятие подсвечено жёлтым (fs-last, инлайн-стиль —
     * читается и на тёмной, и на светлой поверхности). Нумерация занятий
     * абсолютная. $options['past'] = 'visible' — прежняя разметка без скрытия.
     *
     * Каждая строка обёрнута в span и несёт СВОЙ <br>: скрытая строка уносит
     * разрыв с собой, после раскрытия разметка совпадает с классической.
     * Пустые строки-разделители приклеиваются к СЛЕДУЮЩЕЙ строке.
     */
    public function html(array $options = []): string
    {
        $esc = fn (string $line): string => htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
        $bold = fn (string $line): string => '<strong>'.$esc($line).'</strong>';

        // H4434: на публичных поверхностях (страница /raspisanie, страница курса,
        // виджет) даты обёрнуты в <time data-msk-timestamp> — клиентский JS
        // конвертирует их в зону устройства гостя. TG и админка остаются чистым текстом.
        $dateFn = ($options['client_tz'] ?? false)
            ? fn (Carbon $s): string => self::formatDateWithTimestamp($s)
            : fn (Carbon $s): string => self::formatDate($s);

        $head = '<p class="fs-head"><strong>'.$esc($this->title).'</strong></p>';

        $lines = [];

        if ($this->cadence !== null) {
            $lines[] = ['h' => $esc($this->cadence), 'past' => false, 'last' => false];
            $lines[] = ['h' => '', 'past' => false, 'last' => false];
        }

        if ($this->overview !== null) {
            $overviewPast = (bool) $this->overview['is_past'];
            $lines[] = ['h' => $bold($this->overview['label']).':', 'past' => $overviewPast, 'last' => false];
            $lines[] = ['h' => $dateFn(Carbon::parse($this->overview['start'])), 'past' => $overviewPast, 'last' => $overviewPast && $this->lastPast !== null && $this->lastPast['key'] === 'overview'];
        }

        foreach ($this->lessons as $i => $lesson) {
            $lines[] = [
                'h' => $bold($lesson['label']).': '.$dateFn(Carbon::parse($lesson['start'])),
                'past' => (bool) $lesson['is_past'],
                'last' => (bool) $lesson['is_past'] && $this->lastPast !== null && $this->lastPast['key'] === $i,
            ];

            if (($i + 1) % 4 === 0 && isset($this->lessons[$i + 1])) {
                $lines[] = ['h' => '', 'past' => false, 'last' => false];
            }
        }

        $hidePast = ($options['past'] ?? 'hidden') !== 'visible' && $this->lastPast !== null;

        if (! $hidePast) {
            return $head."\n"
                .'<div class="fs-body">'.implode("<br>\n", array_map(fn (array $l): string => self::wrapLine($l['h'], $l['last']), $lines)).'</div>';
        }

        // Режим скрытия: прошедшие строки — span.fs-past[hidden], статус и
        // кнопка живут внутри .fs-body (delegated JS тогглит по нему).
        // H4647: статус и иконка-кнопка собраны в .fs-top (flex: статус
        // слева, иконка 34×34 справа сверху).
        $out = [];
        $gap = '';
        $total = count($lines);
        foreach ($lines as $idx => $line) {
            $br = $idx === $total - 1 ? '' : "<br>\n";
            if ($line['h'] === '') {
                $gap .= $br;

                continue;
            }
            $attrs = $line['past'] ? ' hidden' : '';
            $classes = 'fs-line'.($line['past'] ? ' fs-past' : '').($line['last'] ? ' fs-last' : '');
            $style = $line['last'] ? self::LAST_STYLE : '';
            $out[] = '<span class="'.$classes.'"'.$style.$attrs.'>'.$gap.$line['h'].$br.'</span>';
            $gap = '';
        }

        $inner = '<div class="fs-top">'
            .'<p class="fs-status">'.$esc((string) $this->statusLine()).'</p>'
            // H4647 (MG 13-09-2026): кнопка — иконка 34×34 справа сверху
            // (глаз / перечёркнутый глаз), текст в aria-label + title;
            // инлайн-SVG — без шрифтовой зависимости, работает и в iframe.
            .'<button type="button" class="fs-toggle" aria-expanded="false" aria-label="Показать прошедшие занятия" title="Показать прошедшие занятия">'
            .self::TOGGLE_ICON
            .'</button>'
            .'</div>'
            .implode('', $out);

        return $head."\n"
            .'<div class="fs-body" data-fs-past="hidden">'.$inner.'</div>';
    }

    private const LAST_STYLE = ' style="background:#FDE047;color:#1F2430;padding:0 6px;border-radius:6px;"';

    /**
     * H4647: глаз (показать) / перечёркнутый глаз (скрыть) — какой глиф
     * виден, решает CSS по aria-expanded кнопки; слово «hidden» внутри
     * сознательно не используется (тесты ловят его как маркер скрытых строк).
     */
    private const TOGGLE_ICON =
        '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true" focusable="false">'
        .'<g class="ic-show"><path d="M12 5.5c-4.9 0-8.6 3.1-10.3 5.5a1.7 1.7 0 0 0 0 1.9C3.4 15.4 7.1 18.5 12 18.5s8.6-3.1 10.3-5.6a1.7 1.7 0 0 0 0-1.9C20.6 8.6 16.9 5.5 12 5.5Zm0 10.6a4.1 4.1 0 1 1 4.1-4.1 4.1 4.1 0 0 1-4.1 4.1Zm0-6.3a2.2 2.2 0 1 0 2.2 2.2 2.2 2.2 0 0 0-2.2-2.2Z"/></g>'
        .'<g class="ic-hide"><path d="M12 5.5c-4.9 0-8.6 3.1-10.3 5.5a1.7 1.7 0 0 0 0 1.9C3.4 15.4 7.1 18.5 12 18.5s8.6-3.1 10.3-5.6a1.7 1.7 0 0 0 0-1.9C20.6 8.6 16.9 5.5 12 5.5Zm0 10.6a4.1 4.1 0 1 1 4.1-4.1 4.1 4.1 0 0 1-4.1 4.1Zm0-6.3a2.2 2.2 0 1 0 2.2 2.2 2.2 2.2 0 0 0-2.2-2.2Z"/><path d="M4.2 3.4 20.6 19.8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></g>'
        .'</svg>';

    /** Жёлтая подсветка последнего прошедшего; строка без подсветки — как есть. */
    private static function wrapLine(string $h, bool $last): string
    {
        if ($h === '') {
            return '';
        }

        return $last
            ? '<span class="fs-last"'.self::LAST_STYLE.'>'.$h.'</span>'
            : $h;
    }

    /**
     * Строки поста: [заголовок, ритм?, '', обзорное x2?, занятия...] —
     * жирным помечается только метка занятия/обзорного, дата обычным;
     * '' = пустая строка-разделитель.
     *
     * $futureLimit — не пускать в список больше N будущих занятий (H8890).
     *
     * @return list<string>
     */
    private function telegramLines(?int $futureLimit = null): array
    {
        $bold = fn (string $line): string => '<b>'.htmlspecialchars($line, ENT_QUOTES, 'UTF-8').'</b>';
        $plain = fn (string $line): string => htmlspecialchars($line, ENT_QUOTES, 'UTF-8');

        $lines = [];
        $lines[] = $plain($this->title);

        if ($this->cadence !== null) {
            $lines[] = $plain($this->cadence);
        }

        $lines[] = '';

        if ($this->overview !== null) {
            $lines[] = $bold($this->overview['label']).':';
            $lines[] = $plain($this->overview['date']);
        }

        // Прошедшее — одной строкой, будущее — списком. Иначе длинная серия
        // (грамматика: 50+ будущих занятий) не влезает в 4096 символов Telegram.
        $status = $this->statusLine();
        if ($status !== null) {
            $lines[] = $plain($status);
            $lines[] = '';
        }

        $future = array_values(array_filter($this->lessons, fn (array $lesson): bool => ! $lesson['is_past']));
        if ($futureLimit !== null && $futureLimit > 0) {
            $future = array_slice($future, 0, $futureLimit);
        }
        foreach ($future as $i => $lesson) {
            $lines[] = $bold($lesson['label']).': '.$plain($lesson['date']);

            if (($i + 1) % 4 === 0 && isset($future[$i + 1])) {
                $lines[] = '';
            }
        }

        return $lines;
    }

    /** Занятия одним блоком: «{label}: {date}» + пустая строка после каждого 4-го. */
    private function joinLessons(string $glue): string
    {
        $lines = [];

        foreach ($this->lessons as $i => $lesson) {
            $lines[] = $lesson['label'].': '.$lesson['date'];

            if (($i + 1) % 4 === 0 && isset($this->lessons[$i + 1])) {
                $lines[] = '';
            }
        }

        return implode($glue, $lines);
    }

    /**
     * Ритм-строка из расписания: «Еженедельно по субботам в 11:00 (по МСК)».
     * Два дня — «по вторникам и пятницам»; два времени — «в 11:00 и 19:00».
     * Нерегулярный ритм (3+ дня или 3+ времени) — строку не выдумываем.
     */
    private static function cadenceLine(Collection $lessons): ?string
    {
        if ($lessons->isEmpty()) {
            return null;
        }

        $days = $lessons->map(fn (Schedule $s): int => (int) $s->start->dayOfWeek)
            ->unique()
            // Сортировка Пн..Вс (Carbon: 0=Вс … 6=Сб).
            ->sortBy(fn (int $d): int => ($d + 6) % 7)
            ->values()
            ->all();

        $times = $lessons->map(fn (Schedule $s): string => $s->start->format('H:i'))
            ->unique()
            ->values()
            ->all();

        if (count($days) > 2 || count($times) > 2) {
            return null;
        }

        $dayNames = array_map(fn (int $d): string => self::WEEKDAY_PLURAL[$d], $days);
        // «по вторникам и четвергам» — у второго дня «по» уже не повторяем.
        $first = array_shift($dayNames);
        $rest = array_map(fn (string $d): string => preg_replace('/^по /u', '', $d) ?? $d, $dayNames);
        $dayPart = $first.($rest !== [] ? ' и '.implode(' и ', $rest) : '');

        $firstTime = array_shift($times);
        $timePart = 'в '.$firstTime.($times !== [] ? ' и '.implode(' и ', $times) : '');

        return 'Еженедельно '.$dayPart.' '.$timePart.' (по МСК)';
    }

    /** «7 марта 2026 (суббота), 11:00». Публично с H4392 — переиспользуется отчётом о посещениях. */
    public static function formatDate(Carbon $start): string
    {
        $month = self::MONTHS_GENITIVE[(int) $start->format('n')];
        $weekday = self::WEEKDAY_NOMINATIVE[(int) $start->format('w')];

        return $start->format('j').' '.$month.' '.$start->format('Y').' ('.$weekday.'), '.$start->format('H:i');
    }

    /**
     * H4434 — клиентская конверсия для гостей и embed-виджета (MG 09-09-2026):
     * дата остаётся московской строкой, но несёт data-msk-timestamp (unix) —
     * vanilla-JS на публичных поверхностях перезаписывает время на зону
     * устройства без cookie и без записи в БД (работает в iframe).
     */
    public static function formatDateWithTimestamp(Carbon $start): string
    {
        // timezone() у Carbon мутирует объект НА МЕСТЕ: dateTime-атрибут переводил
        // Carbon в UTC ДО formatDate() — и московский фолбэк-текст печатался по UTC
        // («11:00» вместо «14:00» для МСК-устройств, которым JS-конверсию
        // сознательно не делают). МСК-строка в тексте — дизайн H4434.
        return '<time data-msk-timestamp="'.$start->timestamp.'" datetime="'
            .$start->copy()->timezone('UTC')->toIso8601String().'">'
            .htmlspecialchars(self::formatDate($start->copy()->timezone('Europe/Moscow')), ENT_QUOTES, 'UTF-8').'</time>';
    }

    private const MONTHS_GENITIVE = [
        1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля', 5 => 'мая', 6 => 'июня',
        7 => 'июля', 8 => 'августа', 9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
    ];

    /** 0 = воскресенье … 6 = суббота (format('w')). */
    private const WEEKDAY_NOMINATIVE = [
        0 => 'воскресенье', 1 => 'понедельник', 2 => 'вторник', 3 => 'среда',
        4 => 'четверг', 5 => 'пятница', 6 => 'суббота',
    ];

    /** Пн..Вс + Вс(0) — для «Еженедельно по …». */
    private const WEEKDAY_PLURAL = [
        1 => 'по понедельникам', 2 => 'по вторникам', 3 => 'по средам', 4 => 'по четвергам',
        5 => 'по пятницам', 6 => 'по субботам', 0 => 'по воскресеньям',
    ];
}
