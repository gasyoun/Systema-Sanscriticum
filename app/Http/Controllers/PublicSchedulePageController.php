<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Services\Schedule\FullSchedulePost;
use App\Services\Schedule\TextbookScale;
use App\Support\ScheduleLabel;
use App\Support\ShopCatalogUrl;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * H4340: публичная страница «Расписание» — https://samskrte.ru/raspisanie.
 * Полные расписания всех активных видимых курсов с предстоящими занятиями
 * тем же билдером, что и Telegram-пост (H4328). Виджет /widgets/schedule
 * остаётся встраиваемой поверхностью для samskrtam.ru/raspisanie — эта
 * страница его не заменяет, а дублирует на человеческом домене.
 *
 * H4647 (MG 13-09-2026): единицы расписания пронумерованы и идут по дню
 * недели ближайшего занятия, начиная с понедельника (ничья по дню — по
 * времени старта, затем по названию; прежде был алфавит по title). Над
 * списком — сводка «сколько курсов и кто ведёт» с якорями на места в
 * списке; списки занятий свёрнуты в гармошку (details/summary в виде).
 */
class PublicSchedulePageController extends Controller
{
    /** Именительный падеж; индекс = Carbon dayOfWeekIso (1 = понедельник). */
    private const WEEKDAYS_RU = [
        1 => 'Понедельник',
        2 => 'Вторник',
        3 => 'Среда',
        4 => 'Четверг',
        5 => 'Пятница',
        6 => 'Суббота',
        7 => 'Воскресенье',
    ];

    /**
     * H5233 follow-up: группа без слотов расписания считается живой, пока её
     * последнее занятие (Lesson.lesson_date, кураторская шкала) не старше
     * этого порога в днях. Не в config — единственный потребитель здесь.
     */
    private const RECENT_ACTIVITY_DAYS = 14;

    /**
     * MG 21-09: канва-факстура пробы (CABINET_PROBE_KANVA_COURSE_ID, курс
     * #453 на проде) — это тестовая поверхность cabinet:probe, не живая
     * группа; на публичной /raspisanie/kochergina ей нечего делать.
     */
    private const EXCLUDED_COURSE_IDS = [];

    public function __invoke(Request $request): View
    {
        $courses = collect();
        $teachers = collect();

        // H6313: query-фильтры те же, что у /api/public/schedule (direction —
        // слаг категории, teacher — точное имя из teacher/teachers): пустой
        // параметр = фильтра нет, незнакомое значение = пустой список, без ошибок.
        $direction = $this->stringOrNull($request->query('direction'));
        $teacher = $this->stringOrNull($request->query('teacher'));

        if (config('features.schedule_full_post', false)) {
            $now = now();
            $defaultDurationStart = $now->copy()->subHours(Schedule::DEFAULT_DURATION_HOURS);
            // Match the timetable: a session may belong to a course or one of its groups,
            // and stays on the page until its explicit or inferred end.
            $upcomingSession = fn ($query) => $query->whereNotNull('start')
                ->where(fn ($time) => $time->where('end', '>=', $now)
                    ->orWhere(fn ($withoutEnd) => $withoutEnd->whereNull('end')
                        ->where('start', '>=', $defaultDurationStart)));

            $courses = Course::query()
                ->where('is_active', true)
                ->where('is_visible', true)
                ->where(fn ($query) => $query->whereHas('schedules', $upcomingSession)
                    ->orWhereHas('groups.schedules', $upcomingSession))
                ->when($direction !== null, fn ($query) => $query->whereHas(
                    'categories',
                    fn ($c) => $c->where('slug', $direction),
                ))
                ->when($teacher !== null, fn ($query) => $query->where(fn ($sub) => $sub
                    ->whereHas('teacher', fn ($t) => $t->where('name', $teacher))
                    ->orWhereHas('teachers', fn ($t) => $t->where('name', $teacher))))
                ->orderBy('title')
                ->with(['groups:id,name', 'teacher:id,name'])
                ->get()
                ->map(fn (Course $course): array => $this->row($course))
                ->filter(fn (array $row): bool => $row['posts'] !== [])
                ->values()
                ->sort(fn (array $a, array $b): int => $this->compareRows($a, $b))
                ->values()
                ->map(fn (array $row, int $i): array => ['no' => $i + 1] + $row);

            $teachers = $courses
                ->pluck('course.teacher')
                ->filter()
                ->unique('id')
                ->map(fn ($teacher): array => [
                    // MG 28-09-2026: везде «Имя Отчество Фамилия»; ссылка
                    // строится по исходному имени.
                    'name' => ScheduleLabel::teacherDisplay($teacher->name),
                    'url' => '/online/prepodavatel/'.ShopCatalogUrl::encodeWords($teacher->name),
                ])
                ->values();
        }

        // Показное имя направления для строки фильтра (слаг → имя категории).
        $directionName = null;
        if ($direction !== null) {
            $directionName = (string) (Category::query()->where('slug', $direction)->value('name') ?? $direction);
        }

        return view('schedule.page', [
            'courses' => $courses,
            'teachers' => $teachers,
            'flagOn' => config('features.schedule_full_post', false),
            'filterDirection' => $direction,
            'filterDirectionName' => $directionName,
            'filterTeacher' => $teacher,
        ]);
    }

    /** Та же нормализация query-параметра, что у Api\PublicScheduleController. */
    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * H5233: /raspisanie/kochergina — карточка на каждую живую группу
     * семейства Кочергиной с канва-курсором «Урок N из total» и кликом на
     * заявку (/interest с префиллом интента). Живая группа: (а) та же
     * семантика, что в WeeklyFinishReport::build — прошедшее занятие И
     * предстоящее; ИЛИ (б) последнее прошедшее занятие не старше
     * RECENT_ACTIVITY_DAYS дней (группы без слотов расписания, H5233
     * follow-up). Курсор — TextbookScale::cursor по записям уроков курса
     * (read-only сервис, та же семантика, что у канвы в TG-посте).
     */
    public function groups(): View
    {
        $flagOn = config('features.schedule_full_post', false);
        $rows = $flagOn ? $this->kocherginaRows() : collect();

        return view('schedule.groups', [
            'rows' => $rows,
            'flagOn' => $flagOn,
        ]);
    }

    /**
     * Строки карточек: по одной на живую группу курса семейства Кочергиной.
     *
     * @return Collection<int, array{course: Course, groupName: string, canvasCursor: int, canvasTotal: int, canvasAsOf: ?Carbon, teachers: list<array{name: string, url: string}>, interestUrl: string, joinIntent: string}>
     */
    private function kocherginaRows(): Collection
    {
        // MG 21-09: факстура cabinet:probe не публичная группа.
        $fixtureCourseId = (int) config('cabinet_probe.kanva_fixture_course_id', 0);
        $excluded = array_values(array_filter(array_merge(
            self::EXCLUDED_COURSE_IDS,
            [$fixtureCourseId],
        )));

        $courses = Course::query()
            ->where('is_active', true)
            ->where('is_visible', true)
            ->whereHas('groups')
            ->where('title', 'like', '%Кочерг%')
            ->when($excluded !== [], fn ($q) => $q->whereNotIn('id', $excluded))
            ->with(['groups:id,name', 'teacher:id,name'])
            ->orderBy('title')
            ->get()
            ->filter(fn (Course $course): bool => TextbookScale::courseFamilyPublic((string) $course->title) === 'kochergina');

        // Курсы семейства, где студент уже сидит: для карточки ЧУЖОГО курса
        // того же семейства клик префиллится intent=transfer (H5233).
        $myFamilyCourseIds = $this->studentKocherginaCourseIds();

        $rows = collect();
        $lessonsByCourse = $courses->isEmpty() ? collect() : Lesson::query()
            ->whereIn('course_id', $courses->pluck('id'))
            ->whereNotNull('lesson_date')
            ->whereDate('lesson_date', '<=', now()->toDateString())
            ->orderBy('lesson_date')
            ->get(['course_id', 'title', 'textbook_lesson', 'lesson_date'])
            ->groupBy('course_id');

        foreach ($courses as $course) {
            $lessons = $lessonsByCourse->get($course->id, collect());
            $cursor = TextbookScale::cursor($lessons, 'kochergina');
            $total = (int) TextbookScale::families()['kochergina']['total'];

            $teachers = [];
            if ($course->teacher !== null) {
                $teachers[] = [
                    'name' => $course->teacher->name,
                    'url' => '/online/prepodavatel/'.ShopCatalogUrl::encodeWords($course->teacher->name),
                ];
            }

            $intent = $myFamilyCourseIds->contains(fn (int $id): bool => $id !== (int) $course->id)
                ? 'transfer'
                : 'join';
            $interestUrl = route('course-interest.show', ['course' => $course->slug]).'?intent='.$intent;

            foreach ($course->groups as $group) {
                $sessions = $this->groupSessions($group);
                $hasPast = $sessions->contains(fn (Schedule $s): bool => $this->isPast($s));
                $hasFuture = $sessions->contains(
                    fn (Schedule $s): bool => $s->start !== null && $s->start->isFuture(),
                );

                // H5233 follow-up (живая верификация 21-09, гр.54): у части
                // живых групп расписание и слоты пусты — правда о недавней
                // работе живёт в записях уроков (кураторская нумерация, та же
                // шкала, что у канвы). Живая, если (а) старый критерий целиком
                // (прошлое + будущее занятие/слот расписания), ИЛИ (б) последнее
                // прошедшее занятие (Lesson.lesson_date) не старше двух недель.
                $lastLessonDate = $lessons->max('lesson_date');
                $recentlyActive = $lastLessonDate !== null
                    && $lastLessonDate->isAfter(now()->subDays(self::RECENT_ACTIVITY_DAYS));

                if (! (($hasPast && $hasFuture) || $recentlyActive)) {
                    continue; // не живая: ещё не стартовала или отцвела давно
                }

                $rows->push([
                    'course' => $course,
                    'groupName' => (string) $group->name,
                    'canvasCursor' => $cursor,
                    'canvasTotal' => $total,
                    // Дата актуальности канвы — день последней записи урока
                    // (MG 21-09: «надо написать, на какое число актуально»).
                    'canvasAsOf' => $lastLessonDate,
                    'teachers' => $teachers,
                    'interestUrl' => $interestUrl,
                    'joinIntent' => $intent,
                ]);
            }
        }

        return $rows->sortBy(fn (array $row): string => $row['course']->title.'|'.$row['groupName'])->values();
    }

    /**
     * Курсовые id семейства Кочергиной, к чьим группам студент активен
     * (left_at IS NULL) — основа интента transfer. Гость — пусто.
     *
     * @return Collection<int, int>
     */
    private function studentKocherginaCourseIds(): Collection
    {
        $user = auth()->user();
        if ($user === null) {
            return collect();
        }

        return $user->groups()
            ->wherePivotNull('left_at')
            ->whereHas('courses', fn ($q) => $q->where('is_active', true)->where('title', 'like', '%Кочерг%'))
            ->with('courses:id,title')
            ->get()
            ->flatMap(fn ($group) => $group->courses)
            ->filter(fn (Course $course): bool => TextbookScale::courseFamilyPublic((string) $course->title) === 'kochergina')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();
    }

    /** Сессии группы (та же семантика, что в WeeklyFinishReport::groupSessions). */
    private function groupSessions($group): Collection
    {
        $courseIds = $group->courses()->pluck('courses.id');

        return Schedule::query()
            ->whereNotNull('start')
            ->where(function ($q) use ($group, $courseIds): void {
                $q->where('group_id', $group->id)
                    ->orWhere(fn ($q2) => $q2->whereNull('group_id')->whereIn('course_id', $courseIds));
            })
            ->orderBy('start')
            ->get();
    }

    /** «Прошло» по эффективному концу — та же семантика, что у WeeklyFinishReport. */
    private function isPast(Schedule $s): bool
    {
        return $s->start !== null
            && ($s->end ?? $s->start->copy()->addHours(Schedule::DEFAULT_DURATION_HOURS))->isPast();
    }

    /**
     * Строка списка: курс, его посты и навигационные данные — ближайшее
     * предстоящее занятие (по данным постов, т.е. групп + фолбэк-сирот),
     * его день недели и общее число занятий.
     *
     * MG 28-09-2026: показное название (без текущего года, дни аббревиатурой,
     * предмет грамматики), преподаватель «Имя Отчество Фамилия», подпись
     * ближайшего занятия («пн 20:00») и прогресс («сейчас 6-е (нед. 40)»);
     * irregular — нерегулярный ритм без строки cadence (разовые «Открытые
     * занятия и вебинары»): такие всегда внизу списка, а не в середине.
     *
     * @return array{course: Course, posts: list<FullSchedulePost>, next: ?Carbon, weekdayIso: int, weekdayRu: ?string, lessonsCount: int, displayTitle: string, teacherDisplay: ?string, nextLabel: ?string, progress: ?string, irregular: bool, kind: string}
     */
    private function row(Course $course): array
    {
        $posts = FullSchedulePost::forCourse($course, [ScheduleLabel::class, 'displayTitle']);

        // H6313: irregular — та же семантика, что в compareRows (H5548);
        // вид единицы для бейджа выводится из неё же.
        $irregular = $posts !== []
            && collect($posts)->every(fn (FullSchedulePost $p): bool => $p->cadence === null);

        $next = null;
        $nextIsOverview = false;
        $lessonsCount = 0;
        $pastTotal = 0;

        foreach ($posts as $post) {
            $lessonsCount += count($post->lessons);
            $pastTotal += $post->pastCount;

            // Обзорное — такой же кандидат на ближайшее событие, но не урок:
            // помечаем его, чтобы не показывать номер следующего занятия.
            $events = $post->lessons;
            if ($post->overview !== null) {
                array_unshift($events, $post->overview + ['is_overview' => true]);
            }

            foreach ($events as $event) {
                if ($event['is_past']) {
                    continue;
                }

                $start = Carbon::parse($event['start']);
                if ($next === null || $start->lt($next)) {
                    $next = $start;
                    $nextIsOverview = $event['is_overview'] ?? false;
                }
            }
        }

        return [
            'course' => $course,
            'posts' => $posts,
            'next' => $next,
            'weekdayIso' => $next?->dayOfWeekIso ?? 99,
            'weekdayRu' => $next === null ? null : self::WEEKDAYS_RU[$next->dayOfWeekIso],
            'lessonsCount' => $lessonsCount,
            'displayTitle' => ScheduleLabel::displayTitle($course->title),
            'teacherDisplay' => $course->teacher !== null
                ? ScheduleLabel::teacherDisplay($course->teacher->name)
                : null,
            'nextLabel' => ScheduleLabel::nextLabel($next),
            'progress' => $nextIsOverview ? null : ScheduleLabel::progressLabel($pastTotal, $next),
            'irregular' => $irregular,
            // H6313: бейдж вида на единице расписания. Обзорное занятие и так
            // подписано внутри поста («Обзорное занятие (не в счёт N)»).
            'kind' => $irregular ? 'разовое' : 'обычное',
        ];
    }

    /**
     * Нерегулярные (разовые) — в самый низ; дальше Пн → Вс; ничья по дню —
     * по времени старта; затем по названию.
     */
    private function compareRows(array $a, array $b): int
    {
        if ($a['irregular'] !== $b['irregular']) {
            return $a['irregular'] <=> $b['irregular'];
        }

        if ($a['weekdayIso'] !== $b['weekdayIso']) {
            return $a['weekdayIso'] <=> $b['weekdayIso'];
        }

        $an = $a['next'];
        $bn = $b['next'];

        if ($an instanceof Carbon && $bn instanceof Carbon && ! $an->equalTo($bn)) {
            return $an->getTimestamp() <=> $bn->getTimestamp();
        }

        return $a['course']->title <=> $b['course']->title;
    }
}
