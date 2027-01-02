<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Course;
use App\Models\KanvaTiming;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Services\ClassAttendanceService;
use App\Services\Schedule\CanvasMoney;
use App\Services\Schedule\TextbookScale;
use App\Services\Schedule\WeeklyFinishReport;
use App\Support\FormulaGuard;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Actions;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Консолидированный дашборд посещаемости (GetCourse-паритет GC-B2, H553):
 * rate по студенту/группе/курсу во времени, тренд по неделям, список
 * хронических неявок, экспорт CSV. Только реюз ClassAttendanceService — вся
 * логика подсчёта уже была (forSchedule), здесь только агрегаты.
 */
class AttendanceDashboard extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $navigationGroup = 'Обучение';

    protected static ?int $navigationSort = 27;

    protected static ?string $navigationLabel = 'Посещаемость';

    protected static ?string $title = 'Посещаемость';

    protected static ?string $slug = 'attendance-dashboard';

    protected static string $view = 'filament.pages.attendance-dashboard';

    /** Гейт — тот же, что у соседних учебных отчётов (TeacherAnalytics). */
    public static function canAccess(): bool
    {
        if (! config('features.attendance_dashboard')) {
            return false;
        }

        return RoleGate::any(Roles::ADMIN, Roles::TEACHER);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    private function from(): Carbon
    {
        return now()->subDays((int) config('attendance.default_window_days'));
    }

    /**
     * H5087 (remediation of H5046): teacher_id для скоупа — паттерн
     * TeacherAnalytics::scopeTeacherId. Преподаватель видит только свои
     * курсы/группы (посещаемость, ростер, канва); админ-подобные — null (вся школа).
     */
    private function scopeTeacherId(): ?int
    {
        $user = auth()->user();
        if ($user !== null && $user->isTeacher() && ! $user->isAdminLike()) {
            // teacher_id NULL (нет строки Teacher) -> 0: пустой скоуп, НЕ вся школа.
            return (int) ($user->teacher_id ?? 0);
        }

        return null;
    }

    /**
     * Живые видимые курсы с группами. Преподаватель — только свои
     * (основной или со-преподаватель), как у ростера канвы.
     *
     * @return Builder<Course>
     */
    private function canvasCourses(): Builder
    {
        $teacherId = $this->scopeTeacherId();

        return Course::query()
            ->where('is_active', true)
            ->where('is_visible', true)
            ->whereHas('groups')
            ->when($teacherId !== null, fn ($query) => $query->forTeacher(max(0, $teacherId)));
    }

    /** @return array{students: Collection, groups: Collection, courses: Collection, weekly: Collection, chronic: Collection} */
    public function report(): array
    {
        return app(ClassAttendanceService::class)->dashboard(
            $this->from(),
            now(),
            (int) config('attendance.chronic_absence_threshold'),
            $this->scopeTeacherId(),
        );
    }

    /**
     * H4495 (MG 09-09): ростер «кто на чём» — ТОЛЬКО админка (из публичного
     * поста студенты убраны). Реюз WeeklyFinishReport::build(): имя, последнее
     * занятие, канва-метка, ⚠️ пропуски — по живым грамматикам.
     *
     * @return list<array{course: string, group: string, students: list<array{name: string, last: string, canvas: ?string, missed: int}>}>
     */
    public function canvasRoster(): array
    {
        // H5087: ростер «кто на чём» — персональные данные студентов;
        // преподавателю — только свои курсы (scopeTeacherId-паттерн).
        $report = WeeklyFinishReport::build($this->scopeTeacherId());

        $rows = [];
        foreach ($report as $row) {
            $students = [];
            foreach ($row['students'] as $s) {
                $name = trim((string) $s['user']->name) ?: (string) $s['user']->email;

                $students[] = [
                    'name' => $name,
                    // Готовый текст из билдера (общий формат с плюрализацией).
                    'last' => (string) $s['lastText'],
                    'canvas' => $s['canvas'] ?? null,
                    'missed' => str_starts_with((string) $s['lastText'], 'не был ни разу') ? 0 : $s['missedStreak'],
                ];
            }

            $rows[] = [
                'course' => (string) $row['course']->title,
                'group' => (string) $row['group']->name,
                'students' => $students,
            ];
        }

        return $rows;
    }

    /**
     * H4457 (MG 09-09): покрытие таймкодами — какие живые грамматики имеют
     * канонические таймкоды (kanva_timings), какие ждут ингестии.
     *
     * @return array{rows: list<array{course: string, timings: int, status: string, last: ?string}>, without: int}
     */
    public function canvasTimings(): array
    {
        $rows = [];
        $without = 0;
        $grammar = $this->canvasCourses()
            ->orderBy('title')->get(['id', 'title'])
            ->filter(fn (Course $course): bool => TextbookScale::courseFamilyPublic((string) $course->title) !== null);
        $timingsByCourse = $grammar->isEmpty()
            ? collect()
            : KanvaTiming::query()
                ->whereIntegerInRaw('course_id', $grammar->pluck('id'))
                ->orderBy('id')
                ->get(['id', 'course_id', 'timings', 'valid_status', 'last_ingested_at'])
                ->groupBy('course_id');

        foreach ($grammar as $course) {
            $timings = $timingsByCourse->get($course->id, collect());
            if ($timings->isEmpty()) {
                $without++;

                continue;
            }
            foreach ($timings as $timing) {
                $rows[] = [
                    'course' => (string) $course->title,
                    'timings' => count((array) $timing->timings),
                    'status' => (string) $timing->valid_status,
                    'last' => $timing->last_ingested_at?->format('d.m.Y H:i'),
                ];
            }
        }

        return ['rows' => $rows, 'without' => $without];
    }

    /**
     * H4452 (MG 09-09): transfer view — взаимозаменяемость живых грамматик.
     * Группы по убыванию курсора канвы; совместимость = сосед семейства с
     * |Δкурсор| ≤ 2 (переносимая группа вливается в ближайшую по канве).
     *
     * @return array{rows: list<array{course: string, group: string, family: string, cursor: int, total: int, block: int, blocks_total: int, deviations: int, forecast: ?string, compatible: list<string>}>}
     */
    public function canvasTransfer(): array
    {
        $courses = $this->canvasCourses()
            ->with('groups')
            ->orderBy('title')->get();

        $rows = [];
        foreach ($courses as $course) {
            $family = TextbookScale::courseFamilyPublic((string) $course->title);
            if ($family === null) {
                continue;
            }
            $total = TextbookScale::families()[$family]['total'];
            $lessons = Lesson::where('course_id', $course->id)
                ->whereNotNull('lesson_date')->orderBy('lesson_date')->get();
            $cursor = TextbookScale::cursor($lessons, $family);
            if ($cursor === 0) {
                continue;
            }

            $cursorBlock = 0;
            $deviations = 0;
            foreach ($lessons as $l) {
                $items = TextbookScale::parseTitle((string) $l->title);
                $chitki = array_filter($items, fn (array $i): bool => $i['family'] === $family && $i['kind'] === 'chitka');
                if ($chitki !== []) {
                    if (max(array_column($chitki, 'lesson')) === $cursor) {
                        $cursorBlock = TextbookScale::parseBlockMarker((string) $l->title)
                            ?? (int) ceil($cursor / TextbookScale::lessonsPerBlock());
                    }
                } else {
                    $proverki = array_filter($items, fn (array $i): bool => $i['family'] === $family && $i['kind'] === 'proverka');
                    // H4452: ответвление = занятие, не двигающее и не подкрепляющее
                    // канву (Эмено-only, «Зачитка субхашит», прочие источники).
                    if ($proverki === []) {
                        $deviations++;
                    }
                }
            }
            $blocksTotal = TextbookScale::blocksTotal($course->id, $total);

            $pastSchedules = Schedule::query()
                ->whereNotNull('start')->where('start', '<=', now())
                ->where(function ($q) use ($course): void {
                    $q->where('course_id', $course->id)
                        ->orWhereIn('group_id', $course->groups->pluck('id'));
                })->get();
            $projection = TextbookScale::projection($lessons, $cursor, $total, $family);
            $forecast = null;
            if ($projection !== null) {
                $cadence = TextbookScale::weeklyCadence($pastSchedules);
                $forecast = TextbookScale::finishForecast($projection['projection_sessions'], null, $cadence);
            }

            $rows[$course->id] = [
                'course' => (string) $course->title,
                'group' => $course->groups->pluck('name')->implode(', '),
                'family' => $family,
                'cursor' => $cursor,
                'total' => $total,
                'block' => $cursorBlock,
                'blocks_total' => $blocksTotal,
                'deviations' => $deviations,
                'forecast' => $forecast,
                'compatible' => [],
            ];
        }

        // Совместимость: соседи семейства в допуске ±2 урока (MG: перенос по курсору).
        $titleCounts = array_count_values(array_column($rows, 'course'));
        foreach ($rows as $courseId => &$row) {
            $compatible = [];
            foreach ($rows as $otherId => $other) {
                if ($other['family'] !== $row['family'] || $otherId === $courseId) {
                    continue;
                }
                if (abs($other['cursor'] - $row['cursor']) <= 2) {
                    $label = $other['course'];
                    if ($titleCounts[$label] > 1) {
                        $label .= ' · '.$other['group'].' · #'.$otherId;
                    }
                    $compatible[] = $label.' (Урок '.$other['cursor'].')';
                }
            }
            $row['compatible'] = $compatible;
        }
        unset($row);

        usort($rows, fn (array $a, array $b): int => $b['cursor'] <=> $a['cursor']);

        return ['rows' => $rows];
    }

    /**
     * H4443 (MG 09-09): «ещё в деньгах» по идущим грамматикам — неоплаченные
     * блоки студентов от курсора канвы. Админ-only поверхность, в TG-пост
     * деньги не попадают.
     *
     * @return array{rows: list<array{course: string, group: string, cursor_block: int, blocks_total: int, unpaid: float, students: int}>, total: float}
     */
    public function canvasMoney(): array
    {
        // H5087 (remediation of H5046): блок денег — ТОЛЬКО админ-подобные
        // (докблок H4443 «Админ-only поверхность» теперь enforcement, а не
        // надежда); преподавателю возвращается пустая поверхность.
        if (! auth()->user()?->isAdminLike()) {
            return ['rows' => [], 'total' => 0.0];
        }

        $courses = Course::query()
            ->where('is_active', true)->where('is_visible', true)
            ->whereHas('groups')
            ->with('groups.users')
            ->orderBy('title')->get();

        $rows = [];
        $grand = 0.0;

        foreach ($courses as $course) {
            $family = TextbookScale::courseFamilyPublic((string) $course->title);
            if ($family === null) {
                continue;
            }
            $total = TextbookScale::families()[$family]['total'];
            $lessons = Lesson::where('course_id', $course->id)
                ->whereNotNull('lesson_date')->orderBy('lesson_date')->get();
            $cursor = TextbookScale::cursor($lessons, $family);
            if ($cursor === 0) {
                continue;
            }

            $cursorBlock = 0;
            foreach ($lessons as $l) {
                $chitki = array_filter(
                    TextbookScale::parseTitle((string) $l->title),
                    fn (array $i): bool => $i['family'] === $family && $i['kind'] === 'chitka',
                );
                if ($chitki !== [] && max(array_column($chitki, 'lesson')) === $cursor) {
                    $cursorBlock = TextbookScale::parseBlockMarker((string) $l->title)
                        ?? (int) ceil($cursor / TextbookScale::lessonsPerBlock());
                    break;
                }
            }
            $blocksTotal = TextbookScale::blocksTotal($course->id, $total);

            $unpaid = 0.0;
            $students = collect();
            foreach ($course->groups as $group) {
                foreach ($group->users as $user) {
                    $students->push($user);
                }
            }
            // Один студент может состоять в двух группах одного курса:
            // unpaidFor() считается на пару (user, course), поэтому долг
            // суммируем только по уникальным пользователям.
            foreach ($students->unique('id') as $user) {
                $u = CanvasMoney::unpaidFor($user, $course, $cursorBlock, $blocksTotal);
                $unpaid += $u['amount'];
            }

            if ($students->isEmpty()) {
                continue;
            }

            $grand += $unpaid;
            $rows[] = [
                'course' => (string) $course->title,
                'group' => $course->groups->pluck('name')->implode(', '),
                'cursor_block' => $cursorBlock,
                'blocks_total' => $blocksTotal,
                'unpaid' => round($unpaid, 2),
                'students' => $students->unique('id')->count(),
            ];
        }

        return ['rows' => $rows, 'total' => round($grand, 2)];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('exportCsv')
                ->label('Экспорт CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => $this->exportCsv()),
        ];
    }

    private function exportCsv()
    {
        $report = $this->report();
        $fileName = 'attendance_'.now()->format('Y-m-d_H-i').'.csv';

        return response()->streamDownload(function () use ($report): void {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Студент', 'Ожидалось занятий', 'Посетил', 'Rate %'], ';');

            foreach ($report['students'] as $row) {
                // H5086: имя студента — гостевая строка (самовыбранный local part
                // email), нейтрализуем от spreadsheet-формул.
                fputcsv($file, FormulaGuard::row([
                    $row['user']->name,
                    $row['expected'],
                    $row['attended'],
                    $row['rate'],
                ]), ';');
            }
            fclose($file);
        }, $fileName);
    }
}
