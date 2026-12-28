<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use App\Services\Access\ScheduleGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Строит RFC 5545 VCALENDAR для персонального read-only фида студента
 * (Google Calendar Phase 1 — docs/GOOGLE_CALENDAR_INTEGRATION_ROADMAP.md §3/§7).
 *
 * Источник событий намеренно зеркалит StudentController::calendar() (те же
 * группы, тот же фильтр «карточка живёт до конца занятия»), плюс диапазоны
 * Course/CourseBlock как all-day события — фид не должен расходиться с тем,
 * что студент видит в кабинете. Некорректное окончание (до/в момент старта)
 * для iCalendar считается незаданным, чтобы не отдавать невалидный DTEND.
 *
 * H6347 (будильник T−10 Марциса): фид дополнительно включает группы, где
 * пользователь ПРЕПОДАЁТ (courses.teacher_id / course_teacher pivot), а не
 * только студенческие членства user->groups; каждый VEVENT несёт VALARM
 * -PT10M (подписанные webcal-календари Google/Samsung его игнорируют —
 * дефолт-алерт ставится в приложении, см. docs/ops/TEACHER_ALARM_T10_SAMSUNG_RUNBOOK.md).
 */
class IcsFeedBuilder
{
    /** Алерт «за 10 минут» — выбранный T−10 решения MG от 10-10-2026. */
    public const VALARM_TRIGGER = '-PT10M';

    public function build(User $user): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Systema-Sanscriticum//Calendar Feed//RU',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$this->escape(config('app.name').' — расписание'),
        ];

        foreach ($this->scheduleEvents($user) as $schedule) {
            array_push($lines, ...$this->scheduleToVevent($schedule));
        }

        foreach ($this->courseBlockEvents($user) as $block) {
            array_push($lines, ...$this->courseBlockToVevent($block));
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([$this, 'fold'], $lines))."\r\n";
    }

    /** @return Collection<int, Schedule> */
    private function scheduleEvents(User $user)
    {
        // H6347 — студент идёт по user->groups, преподаватель — по группам
        // своих курсов (courses.teacher_id или course_teacher pivot).
        $groupIds = $user->groups->pluck('id')
            ->merge($this->taughtGroupIds($user))
            ->unique()
            ->values();

        $now = now();
        $defaultDurationStart = $now->copy()->subHours(Schedule::DEFAULT_DURATION_HOURS);

        return Schedule::with(['course', 'group'])
            ->when(
                ! app(ScheduleGate::class)->staffSeesEveryClass($user),
                fn ($query) => $query->visibleInStudentCabinet(),
            )
            ->where(function ($query) use ($groupIds) {
                $query->whereIn('group_id', $groupIds)
                    ->orWhereNull('group_id');
            })
            ->where(function ($query) use ($now, $defaultDurationStart) {
                $query->where(fn ($q) => $q->where('end', '>=', $now)->whereColumn('end', '>', 'start'))
                    ->orWhere(fn ($q) => $q->where('start', '>=', $defaultDurationStart)
                        ->where(fn ($end) => $end->whereNull('end')->orWhereColumn('end', '<=', 'start')));
            })
            ->orderBy('start', 'asc')
            ->get();
    }

    /** @return Collection<int, CourseBlock> */
    private function courseBlockEvents(User $user)
    {
        $courseIds = $user->groups->flatMap(fn ($group) => $group->courses->pluck('id'))
            ->merge($user->courses->pluck('id'))
            ->unique()
            ->values();

        return CourseBlock::whereIn('course_id', $courseIds)
            ->whereNotNull('starts_at')
            ->when(
                ! app(ScheduleGate::class)->staffSeesEveryClass($user),
                fn ($query) => $query->whereHas('course', fn ($course) => $course->where('is_active', true)),
            )
            ->with('course')
            ->orderBy('starts_at')
            ->get();
    }

    /** Группы, где пользователь преподаёт (основной или со-препод) — H6347. */
    private function taughtGroupIds(User $user): Collection
    {
        // Карточка преподавателя сама по себе не даёт роль. Без роли
        // «преподаватель» фид не должен подмешивать чужие группы и Zoom.
        if (! $user->isTeacher() || $user->teacher_id === null) {
            return collect();
        }

        return Group::query()
            ->whereHas('courses', fn ($query) => $query->forTeacher($user->teacher_id))
            ->pluck('id');
    }

    private function scheduleToVevent(Schedule $schedule): array
    {
        // RFC 5545 §3.8.2.2: a timed event must end strictly after its start.
        $end = $schedule->end?->gt($schedule->start)
            ? $schedule->end
            : $schedule->start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS);

        $descriptionParts = [];
        if ($schedule->zoom_join_url) {
            $descriptionParts[] = 'Zoom: '.$schedule->zoom_join_url;
        } elseif ($schedule->link) {
            $descriptionParts[] = 'Ссылка: '.$schedule->link;
        }

        $title = filled($schedule->title) ? $schedule->title : ($schedule->course->title ?? 'Занятие');
        $lines = [
            'BEGIN:VEVENT',
            'UID:schedule-'.$schedule->id.'@'.$this->uidHost(),
            'DTSTAMP:'.$this->utcStamp(now()),
            'DTSTART:'.$this->utcStamp($schedule->start),
            'DTEND:'.$this->utcStamp($end),
            'SUMMARY:'.$this->escape($title),
        ];

        if ($descriptionParts !== []) {
            $lines[] = 'DESCRIPTION:'.$this->escape(implode('\n', $descriptionParts));
        }
        if ($schedule->zoom_join_url || $schedule->link) {
            $lines[] = 'LOCATION:'.$this->escape($schedule->zoom_join_url ?: $schedule->link);
        }

        // H6347 — будильник T−10 в каждом VEVENT. ВАЖНО: подписанные (webcal)
        // календари Google/Samsung VALARM игнорируют — дефолт-алерт ставится
        // в приложении (docs/ops/TEACHER_ALARM_T10_SAMSUNG_RUNBOOK.md).
        array_push($lines, ...$this->valarmLines('Через 10 минут: '.$title));

        $lines[] = 'END:VEVENT';

        return $lines;
    }

    private function courseBlockToVevent(CourseBlock $block): array
    {
        $start = $block->starts_at->copy()->startOfDay();
        // DTEND для all-day событий в RFC 5545 эксклюзивен — берём день ПОСЛЕ
        // последнего дня блока. Если окончание отсутствует или раньше начала,
        // оставляем однодневное событие, как и для блока без окончания.
        $lastDay = ($block->ends_at ?? $block->starts_at)->copy()->startOfDay();
        $end = ($lastDay->lt($start) ? $start->copy() : $lastDay)->addDay();
        $title = ($block->course->title ?? 'Курс').' — '.(filled($block->title) ? $block->title : 'блок '.$block->number);

        return [
            'BEGIN:VEVENT',
            'UID:course-block-'.$block->id.'@'.$this->uidHost(),
            'DTSTAMP:'.$this->utcStamp(now()),
            'DTSTART;VALUE=DATE:'.$start->format('Ymd'),
            'DTEND;VALUE=DATE:'.$end->format('Ymd'),
            'SUMMARY:'.$this->escape($title),
            'TRANSP:TRANSPARENT',
            ...$this->valarmLines($title),
            'END:VEVENT',
        ];
    }

    /** Компонент VALARM «за T−10» (RFC 5545 §3.6.6) — вложен в каждый VEVENT. */
    private function valarmLines(string $label): array
    {
        return [
            'BEGIN:VALARM',
            'ACTION:DISPLAY',
            'DESCRIPTION:'.$this->escape($label),
            'TRIGGER:'.self::VALARM_TRIGGER,
            'END:VALARM',
        ];
    }

    private function utcStamp(\DateTimeInterface $dt): string
    {
        return Carbon::instance($dt)->clone()->utc()->format('Ymd\THis\Z');
    }

    private function uidHost(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return $host ?: 'systema-sanscriticum.local';
    }

    /** Экранирование текстовых полей per RFC 5545 §3.3.11. */
    private function escape(string $value): string
    {
        return str_replace(
            ['\\', ',', ';', "\r\n", "\n", "\r"],
            ['\\\\', '\\,', '\\;', '\\n', '\\n', '\\n'],
            $value
        );
    }

    /** Фолдинг строк на 75 октетах с продолжением через "\r\n " per RFC 5545 §3.1. */
    private function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $chunks = mb_str_split($line, 1);
        $folded = '';
        $lineLength = 0;

        foreach ($chunks as $chunk) {
            $chunkLength = strlen($chunk);
            if ($lineLength + $chunkLength > 75) {
                $folded .= "\r\n ";
                $lineLength = 1;
            }
            $folded .= $chunk;
            $lineLength += $chunkLength;
        }

        return $folded;
    }
}
