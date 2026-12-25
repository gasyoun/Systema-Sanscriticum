<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonView;
use App\Models\WebinarAttendance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Аналитика по студентам конкретного преподавателя: посуточная воронка просмотров
 * и прогресс студентов. Просмотры берутся из lesson_views (одна строка на
 * студента+урок), факт прохождения — из lesson_user.is_completed.
 * teacherId=null → агрегат по всем курсам (для админа).
 */
class TeacherAnalytics
{
    // A view is counted once even if historical duplicate lesson_user rows exist.
    // LessonView.is_completed is never maintained by the completion action.
    private const COMPLETED_VIEW = 'EXISTS (SELECT 1 FROM lesson_user WHERE lesson_user.user_id = lesson_views.user_id AND lesson_user.lesson_id = lesson_views.lesson_id AND lesson_user.is_completed = ?)';

    private ?Collection $courseIdSnapshot = null;

    public function __construct(private ?int $teacherId = null) {}

    public static function for(?int $teacherId): self
    {
        return new self($teacherId);
    }

    /** Builds a fresh course scope for one dashboard render. */
    public static function snapshotFor(?int $teacherId): self
    {
        $snapshot = self::for($teacherId);
        $snapshot->courseIdSnapshot = $snapshot->courseIds();

        return $snapshot;
    }

    /** ID курсов преподавателя (или все, если teacherId не задан). */
    public function courseIds(): Collection
    {
        return $this->courseIdSnapshot ?? Course::query()
            ->when($this->teacherId !== null, fn ($q) => $q->where('teacher_id', $this->teacherId))
            ->pluck('id');
    }

    /**
     * Посуточная воронка просмотров: сколько уроков ВПЕРВЫЕ открыли по дням
     * (first_opened_at) за последние $days дней. Возвращает дату→счётчик за все
     * дни периода (нули включительно), от старых к новым.
     *
     * @return array<string, int>
     */
    public function dailyOpens(int $days = 30): array
    {
        $courseIds = $this->courseIds();
        $since = now()->subDays($days - 1)->startOfDay();

        $counts = LessonView::query()
            ->whereIn('course_id', $courseIds)
            ->where('first_opened_at', '>=', $since)
            ->selectRaw('DATE(first_opened_at) as d, COUNT(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd');

        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $since->copy()->addDays($i)->toDateString();
            $series[$date] = (int) ($counts[$date] ?? 0);
        }

        return $series;
    }

    /**
     * Воронка по студентам преподавателя.
     *
     * @return array{opened: int, completed_any: int, lessons_total: int, views_completed: int}
     */
    public function funnel(): array
    {
        $courseIds = $this->courseIds();

        $counts = LessonView::query()->whereIn('course_id', $courseIds)
            ->selectRaw('COUNT(DISTINCT user_id) as opened')
            ->selectRaw('COUNT(DISTINCT CASE WHEN '.self::COMPLETED_VIEW.' THEN user_id END) as completed_any', [true])
            ->selectRaw('COUNT(CASE WHEN '.self::COMPLETED_VIEW.' THEN 1 END) as views_completed', [true])
            ->first();
        $lessonsTotal = Lesson::query()->whereIn('course_id', $courseIds)->count();

        return [
            'opened' => (int) $counts->opened,
            'completed_any' => (int) $counts->completed_any,
            'lessons_total' => $lessonsTotal,
            'views_completed' => (int) $counts->views_completed,
        ];
    }

    /**
     * Прогресс по каждому начатому курсу преподавателя, от меньшего к большему.
     *
     * @return Collection<int, array{user_id: int, name: string, course_title: string, completed: int, total: int, percent: int, last_seen: ?string}>
     */
    public function studentProgress(): Collection
    {
        $courseIds = $this->courseIds();
        $lessonCounts = Lesson::query()->whereIn('course_id', $courseIds)
            ->selectRaw('course_id, COUNT(*) as lesson_count')
            ->groupBy('course_id')
            ->pluck('lesson_count', 'course_id');

        return LessonView::query()
            ->whereIn('lesson_views.course_id', $courseIds)
            ->join('users', 'users.id', '=', 'lesson_views.user_id')
            ->join('courses', 'courses.id', '=', 'lesson_views.course_id')
            ->groupBy('lesson_views.user_id', 'users.name', 'lesson_views.course_id', 'courses.title')
            ->selectRaw('lesson_views.user_id as user_id, users.name as name, lesson_views.course_id, courses.title as course_title')
            ->selectRaw('COUNT(CASE WHEN '.self::COMPLETED_VIEW.' THEN 1 END) as completed', [true])
            ->selectRaw('MAX(lesson_views.last_opened_at) as last_seen')
            ->get()
            ->map(function ($row) use ($lessonCounts): array {
                $completed = (int) $row->completed;
                $totalLessons = (int) ($lessonCounts[$row->course_id] ?? 0);

                return [
                    'user_id' => (int) $row->user_id,
                    'name' => (string) $row->name,
                    'course_title' => (string) $row->course_title,
                    'completed' => $completed,
                    'total' => $totalLessons,
                    'percent' => $totalLessons > 0 ? (int) round($completed / $totalLessons * 100) : 0,
                    'last_seen' => $row->last_seen ? Carbon::parse($row->last_seen)->toDateTimeString() : null,
                ];
            })
            ->sortBy('percent')
            ->values();
    }

    /**
     * Посещаемость вебинаров (из webinar_attendances, Zoom participant-вебхуки):
     * по одной строке на вебинар-занятие курсов преподавателя, новые сверху.
     * `attendees` — уникальные участники (студент по user_id, гость по uuid-сессии),
     * `known` — из них сопоставленные студенты, `avg_minutes` — средняя длительность.
     *
     * @return Collection<int, array{schedule_id: int, title: string, start: ?string, attendees: int, known: int, avg_minutes: ?int}>
     */
    public function webinarAttendance(int $limit = 20): Collection
    {
        $courseIds = $this->courseIds();

        return WebinarAttendance::query()
            ->join('schedules', 'schedules.id', '=', 'webinar_attendances.schedule_id')
            ->whereIn('schedules.course_id', $courseIds)
            ->groupBy('schedules.id', 'schedules.title', 'schedules.start')
            ->selectRaw('schedules.id as schedule_id, schedules.title as title, schedules.start as start')
            // COALESCE(user_id, uuid): студент дедуплицируется по user_id, гость — по сессии.
            ->selectRaw('COUNT(DISTINCT COALESCE(webinar_attendances.user_id, webinar_attendances.zoom_participant_uuid)) as attendees')
            ->selectRaw('COUNT(DISTINCT webinar_attendances.user_id) as known') // NULL-гости не считаются
            ->selectRaw('AVG(webinar_attendances.duration_seconds) as avg_dur')
            // Студенты, перешедшие по трекинг-ссылке (надёжная привязка, даже если
            // Zoom не опознал их по email).
            ->selectRaw('(SELECT COUNT(*) FROM schedule_join_clicks sjc WHERE sjc.schedule_id = schedules.id) as clicked')
            ->orderByDesc('schedules.start')
            ->limit($limit)
            ->get()
            ->map(fn ($row): array => [
                'schedule_id' => (int) $row->schedule_id,
                'title' => (string) $row->title,
                'start' => $row->start ? Carbon::parse($row->start)->toDateTimeString() : null,
                'attendees' => (int) $row->attendees,
                'known' => (int) $row->known,
                'clicked' => (int) $row->clicked,
                'avg_minutes' => $row->avg_dur ? (int) round($row->avg_dur / 60) : null,
            ]);
    }
}
