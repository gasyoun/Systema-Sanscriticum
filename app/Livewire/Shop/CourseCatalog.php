<?php

declare(strict_types=1);

namespace App\Livewire\Shop;

use App\Models\Category;
use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\CourseWaitlistItem;
use App\Models\MarketingSetting;
use App\Models\Payment;
use App\Models\Teacher;
use App\Models\WaitlistVote;
use App\Services\Membership\PrivateArchiveEligibility;
use App\Support\CourseCadence;
use App\Support\FlagshipExperiments;
use App\Support\InternalAccounts;
use App\Support\ShopCatalogUrl;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

class CourseCatalog extends Component
{
    public string $search = '';

    /**
     * Список ID выбранных категорий.
     * Всегда переиндексирован, иначе ломается сериализация в URL.
     */
    public array $categoryIds = [];

    public string $teacherId = '';

    /** Возможные значения: '' | ключ из Course::FORMATS (live/enrolling/recorded). */
    public string $format = '';

    /** Уровень: '' | ключ из Course::LEVELS (beginner/continuing/advanced). */
    public string $level = '';

    /**
     * Подсказки «Часто ищут» под строкой поиска. Подбираются под слова,
     * реально встречающиеся в названиях курсов (LIKE по title), чтобы клик
     * не приводил к пустой выдаче.
     */
    public array $popularSearches = ['Грамматика', 'Санскрит', 'Хинди', 'Бхагавад-гита', 'Кочергина'];

    /**
     * Начальное состояние фильтров резолвится контроллером из
     * /online/{facets} (App\Support\ShopCatalogUrl) — сам компонент больше не
     * управляет query string (H3xxx: /online?cat[0]=3 читался как плохой
     * SEO-слаг). Адрес после клика синхронизируется в render() ниже.
     *
     * @param  int[]  $initialCategoryIds
     */
    public function mount(
        array $initialCategoryIds = [],
        string $initialTeacherId = '',
        string $initialFormat = '',
        string $initialLevel = '',
        string $initialSearch = '',
    ): void {
        $this->categoryIds = array_values($initialCategoryIds);
        $this->teacherId = $initialTeacherId;
        $this->format = $initialFormat;
        $this->level = $initialLevel;
        $this->search = $initialSearch;
        // H5134 — мои сердечки в каталоге: 'c:{id}'-ключи, flag OFF / гость — [].
        $this->favoriteKeys = array_map(
            fn (int $courseId): string => 'c:'.$courseId,
            CourseFavorite::favoritedCourseIdsForCurrentViewer(),
        );
    }

    /**
     * H5134 — ключи сердечек текущего зрителя ('c:{id}') для отметки на
     * карточках каталога. Читается один раз на маунте; toggle живёт в JS
     * (courseFavorite), перегидрации Livewire не нужны.
     */
    public array $favoriteKeys = [];

    public function toggleCategory(int $id): void
    {
        $key = array_search($id, $this->categoryIds, true);

        if ($key === false) {
            $this->categoryIds[] = $id;
        } else {
            unset($this->categoryIds[$key]);
            $this->categoryIds = array_values($this->categoryIds);
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'categoryIds', 'teacherId', 'format', 'level']);
    }

    /** Сбросить только категории — для чипа «Все» в ленте категорий */
    public function resetCategories(): void
    {
        $this->categoryIds = [];
    }

    /** Базовый запрос с применёнными фильтрами — переиспользуется для count и для выборки */
    private function baseQuery()
    {
        return PrivateArchiveEligibility::scopePublic(Course::query())
            ->withOwnCatalogCard()
            ->where('is_visible', true)
            ->when($this->search !== '', function ($q) {
                // В ссылке каталога пробел и дефис неразличимы. Одинокие дефисы ищем буквально.
                $foldSeparators = strpbrk($this->search, '- ') !== false && trim($this->search, '- ') !== '';
                $term = $foldSeparators ? str_replace('-', ' ', $this->search) : $this->search;
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
                $titleSql = $foldSeparators ? "REPLACE(courses.title, '-', ' ')" : 'courses.title';
                $teacherNameSql = $foldSeparators ? "REPLACE(teachers.name, '-', ' ')" : 'teachers.name';
                // Свободный текст матчит и название курса, и преподавателя (H7589):
                // основной — через courses.teacher_id, со-преподы — через pivot
                // course_teacher; тот же спариватель, что у фасета forTeacher.
                $q->where(function ($qq) use ($titleSql, $teacherNameSql, $like) {
                    $qq->whereRaw($titleSql.' LIKE ?', [$like])
                        ->orWhereHas('teachers', fn ($t) => $t->whereRaw($teacherNameSql.' LIKE ?', [$like]))
                        ->orWhereIn('teacher_id', Teacher::query()->whereRaw($teacherNameSql.' LIKE ?', [$like])->select('id'));
                });
            })
            ->when(! empty($this->categoryIds), function ($q) {
                $q->whereHas('categories', fn ($qq) => $qq->whereIn('categories.id', $this->categoryIds)
                );
            })
            // Фильтр по преподавателю включает курсы, где он основной ИЛИ со-препод.
            ->when($this->teacherId !== '', fn ($q) => $q->forTeacher((int) $this->teacherId))
            ->when(in_array($this->format, Course::FORMATS, true),
                fn ($q) => $q->where('format', $this->format)
            )
            ->when(array_key_exists($this->level, Course::LEVELS),
                fn ($q) => $q->where('level', $this->level)
            );
    }

    #[Computed]
    public function categories()
    {
        $hasFormatFilter = in_array($this->format, Course::FORMATS, true);
        $categories = Category::query()
            ->where('is_visible', true)
            ->orderBy('sort_order')
            ->withCount([
                'courses' => fn ($q) => PrivateArchiveEligibility::scopePublic($q->withOwnCatalogCard()->where('is_visible', true))
                    ->when($hasFormatFilter, fn ($q) => $q->where('format', $this->format)),
            ])
            ->get();

        // Если в выбранном формате нет подходящих тем, шаблон предлагает весь каталог.
        if ($hasFormatFilter && ! $categories->contains(fn (Category $category) => $category->courses_count > 0)) {
            return $categories->take(0);
        }

        return $categories;
    }

    #[Computed]
    public function teachers()
    {
        $visibleCourses = fn ($q) => PrivateArchiveEligibility::scopePublic($q->withOwnCatalogCard()->where('is_visible', true));

        return Teacher::query()
            ->where(fn ($query) => $query->whereHas('courses', $visibleCourses)->orWhereHas('coTaughtCourses', $visibleCourses))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Сколько видимых курсов у каждого уровня — БЕЗ учёта самого фильтра уровня,
     * чтобы чипы не «схлопывались» при выборе. Чипы уровней показываются только
     * когда владелец классифицировал хотя бы один курс.
     */
    #[Computed]
    public function levelCounts(): array
    {
        return PrivateArchiveEligibility::scopePublic(Course::query())
            ->withOwnCatalogCard()
            ->where('is_visible', true)
            ->whereNotNull('level')
            ->selectRaw('level, count(*) as cnt')
            ->groupBy('level')
            ->pluck('cnt', 'level')
            ->all();
    }

    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->search !== ''
            || ! empty($this->categoryIds)
            || $this->teacherId !== ''
            || $this->format !== ''
            || $this->level !== '';
    }

    /** @return array<string, string> */
    #[Computed]
    public function formatPaths(): array
    {
        $categorySlugs = $this->categoryIds === []
            ? []
            : Category::whereIn('id', $this->categoryIds)->orderBy('slug')->pluck('slug')->all();

        $teacherName = $this->teacherId === ''
            ? null
            : optional(Teacher::find($this->teacherId))->name;

        $paths = [];
        foreach (array_unique(['', ...Course::FORMATS, $this->format]) as $format) {
            $paths[$format] = ShopCatalogUrl::build(
                categorySlugs: $categorySlugs,
                format: $format,
                level: $this->level,
                teacherName: $teacherName,
                search: $this->search,
            );
        }

        return $paths;
    }

    /** @return array<string, string> */
    #[Computed]
    public function formatLinks(): array
    {
        return array_map(
            fn (string $path): string => url(implode('/', array_map('rawurlencode', explode('/', $path)))),
            $this->formatPaths,
        );
    }

    /**
     * Адрес в браузере всегда пересобирается канонически из текущего состояния
     * (App\Support\ShopCatalogUrl::FACET_ORDER), а не накапливается по клику —
     * так на одно состояние фильтров всегда один URL, независимо от порядка
     * кликов. replaceState (не pushState) — один тап «назад» уводит с
     * каталога целиком, а не откручивает фильтры по одному.
     */
    private function syncBrowserUrl(): void
    {
        $this->js('history.replaceState(history.state, "", '.json_encode($this->formatPaths[$this->format]).')');
    }

    public function render(): View
    {
        $this->syncBrowserUrl();

        // Каталог отдаётся целиком (как у online.synchronize.ru) — без догрузки порциями.
        // При нескольких сотнях курсов это всё ещё один лёгкий запрос.
        $courses = $this->baseQuery()
            ->with([
                'tariffs' => fn ($q) => $q->where('is_active', true)->orderBy('price'),
                'teacher:id,name',
                'categories:id,name,slug,color,icon',
                // Только формат карточки (4:3) — designReadiness() в других
                // местах грузит все три сам, тут лишние форматы не нужны.
                'designAssets' => fn ($q) => $q->where('format', '4:3'),
            ])
            ->latest('id')
            ->get();

        $totalCount = $courses->count();

        // Итоги по секциям (формату) для заголовков «Идут сейчас N» / «В записи N».
        $sectionTotals = $courses
            ->groupBy(fn ($c) => $c->format ?: 'other')
            ->map->count();

        $purchasedByCourse = [];
        if (Auth::check()) {
            $purchasedByCourse = Payment::query()
                ->real() // conditional-доступ «под обещание» — не покупка, блок должен остаться оплачиваемым
                ->where('user_id', Auth::id())
                ->whereIn('course_id', $courses->pluck('id'))
                ->paid()
                // H4456: курс с истёкшим окном доступа снова считается покупаемым.
                ->withoutExpiredAccessWindow()
                ->get(['course_id', 'tariff'])
                ->groupBy('course_id')
                ->map(fn ($rows) => $rows->pluck('tariff')->filter()->unique()->values()->all())
                ->all();
        }

        $nextStepByCourse = [];
        if (FlagshipExperiments::nextStepEnabled()) {
            $request = request();
            foreach ($courses as $course) {
                if (! FlagshipExperiments::isFlagship($course)) {
                    continue;
                }
                $nextStepByCourse[$course->id] = FlagshipExperiments::nextStepLinks($course);
                FlagshipExperiments::recordCardImpression($course, $request);
            }
        }

        // Ритм живых потоков (день/время/сколько осталось) — из расписания.
        // Считаем ОДНИМ проходом по live + enrolling: у «Идёт набор» расписание
        // уже есть (слот и дата первого занятия), календаря у записей нет.
        $cadenceByCourse = CourseCadence::forMany(
            $courses->whereIn('format', ['live', 'enrolling'])->values()
        );

        // Ждун в каталоге: курс, привязанный к строке списка ожидания,
        // без тарифов перестаёт быть тупиком «Набор закрыт» — карточка показывает
        // прогресс голосов и кнопку «Намерен участвовать» (механика /online/zhdun).
        // Тот же скоуп, что на витрине ждуна (is_listed, без closed/scheduled).
        // Флаг OFF — карточки живут как раньше, лишнего запроса нет.
        // Голоса студентов, не staff (рулинг MG 26-10-2026): счётчик карточки
        // обязан совпадать со счётчиком витрины, страницы курса и с числом,
        // которое вернёт голосование (иначе подпись прогресса «прыгнет»).
        $waitlistByCourse = [];
        $votedWaitlistIds = [];
        $votedWaitlistPrefs = [];
        if ((bool) config('features.waitlist_voting', false) && $courses->isNotEmpty()) {
            $waitlistItems = CourseWaitlistItem::query()
                ->where('is_listed', true)
                ->whereIn('course_id', $courses->pluck('id'))
                ->whereNotIn('status', [
                    CourseWaitlistItem::STATUS_CLOSED,
                    CourseWaitlistItem::STATUS_SCHEDULED,
                ])
                ->withCount(['votes as votes_count' => fn ($q) => $q->whereNotIn('user_id', InternalAccounts::ids())])
                ->get();

            $waitlistByCourse = $waitlistItems->keyBy('course_id')->all();

            // «Я уже голосовал» — карточка в состоянии «Голос учтен» (как на ждуне),
            // H4206: рядом — моё пожелание времени (id строки → morning|day|evening|any).
            if (Auth::check() && $waitlistItems->isNotEmpty()) {
                $myVotes = WaitlistVote::query()
                    ->where('user_id', Auth::id())
                    ->whereIn('course_waitlist_item_id', $waitlistItems->modelKeys())
                    ->get(['course_waitlist_item_id', 'slot_preference']);

                foreach ($myVotes as $myVote) {
                    $votedWaitlistIds[] = (int) $myVote->course_waitlist_item_id;
                    $votedWaitlistPrefs[(int) $myVote->course_waitlist_item_id] = $myVote->slot_preference;
                }
            }
        }

        return view('livewire.shop.course-catalog', [
            'courses' => $courses,
            'cadenceByCourse' => $cadenceByCourse,
            'totalCount' => $totalCount,
            'sectionTotals' => $sectionTotals,
            'purchasedByCourse' => $purchasedByCourse,
            'deposit' => MarketingSetting::cached(),
            'nextStepByCourse' => $nextStepByCourse,
            'waitlistByCourse' => $waitlistByCourse,
            'votedWaitlistIds' => $votedWaitlistIds,
            'votedWaitlistPrefs' => $votedWaitlistPrefs,
        ]);
    }
}
