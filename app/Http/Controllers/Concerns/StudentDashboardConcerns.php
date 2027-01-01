<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ActivityEvent;
use App\Models\Course;
use App\Models\CourseFavorite;
use App\Models\CourseWaitlistItem;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\PranaPerk;
use App\Models\PranaRedemption;
use App\Models\Schedule;
use App\Models\ScheduleAccessGrant;
use App\Models\SubscriberMagnet;
use App\Models\WaitlistVote;
use App\Services\Access\GuestSeatEligibility;
use App\Services\Access\GuestSeatRecordings;
use App\Services\Access\ScheduleGate;
use App\Services\AccessDiagnosticsService;
use App\Services\Activity\CabinetTelemetry;
use App\Services\Activity\FunnelTelemetry;
use App\Services\Cabinet\GrammarLadder;
use App\Services\Cabinet\RecordingsCatalog;
use App\Services\Cabinet\RecoveryState;
use App\Services\Cabinet\RecoveryStateResolver;
use App\Services\DebtPaymentResolver;
use App\Services\HindiProgrammePlaylist;
use App\Services\Leaderboard\LeaderboardService;
use App\Services\Learning\ExternalLearningProgressService;
use App\Services\Membership\BuhlerMembersOnlyLessons;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ClubMembershipService;
use App\Services\Membership\LadderV2;
use App\Services\Membership\ThreeTierOffer;
use App\Services\Prana\PranaService;
use App\Services\Prana\PranaSettings;
use App\Services\Schedule\TextbookScale;
use App\Services\StudentDebtsService;
use App\Support\Badges;
use App\Support\OnboardingChecklist;
use App\Support\PranaLeaderboard;
use App\Support\StudentAvailability;
use App\Support\Timezone;
use App\Support\VisualDcsEntitlement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Domain-scoped concern for StudentController — extracted by H4978 split
 * (recovered under H5245 PR-sweep). Implementations are main's current bodies.
 */
trait StudentDashboardConcerns
{
    /**
     * Главная панель (Мои курсы)
     */
    public function dashboard()
    {
        $user = auth()->user();

        ['courses' => $courses, 'nextLessonByCourseId' => $nextLessonByCourseId, 'completedLessonIds' => $completedLessonIds]
            = $this->loadDashboardCourseData($user);

        ['certificates' => $certificates, 'pranaTransactions' => $pranaTransactions, 'pranaRewards' => $pranaRewards,
            'pranaReasons' => $pranaReasons, 'pranaLeaderboards' => $pranaLeaderboards, 'pranaLeaderboard' => $pranaLeaderboard,
            'gamificationBoards' => $gamificationBoards, 'badges' => $badges, 'pranaPerks' => $pranaPerks,
            'pranaRedemptions' => $pranaRedemptions] = $this->loadDashboardGamificationData($user);

        ['debts' => $debts, 'debtsByCourseId' => $debtsByCourseId, 'paidUntilByCourseId' => $paidUntilByCourseId,
            'debtPayOptions' => $debtPayOptions] = $this->loadDashboardDebtsData($user, $courses);

        $trialLessons = $this->loadDashboardTrialLessons($user, $courses);

        // Гостевые места (01-12-2026): «одно бесплатное занятие на чужой курс».
        // При выключенном флаге отдаём пустой каталог — партиал не рисуется.
        ['guestSeatCatalogue' => $guestSeatCatalogue, 'guestSeatsEnabled' => $guestSeatsEnabled]
            = $this->loadDashboardGuestSeats($user, $courses);
        $guestRecordings = app(GuestSeatRecordings::class)->forUser($user);

        ['onboarding' => $onboarding, 'homeworkAlerts' => $homeworkAlerts]
            = $this->loadDashboardOnboardingAndHomeworkAlerts($user);

        $continueLearningAction = $this->buildContinueLearningAction(
            $courses,
            $nextLessonByCourseId,
            $completedLessonIds,
            $debts,
            $debtPayOptions,
            $trialLessons,
            $homeworkAlerts,
        );

        // «Полка подписчика» (H324): бесплатные магниты для подписчиков рассылки.
        // Пустая коллекция, когда флаг OFF или пользователь не подписчик — partial
        // сам ничего не рендерит. Платного доступа не касается.
        $subscriberMagnets = (config('features.newsletter_subscribe') && $user->isNewsletterSubscriber())
            ? SubscriberMagnet::active()->get()
            : collect();

        // R29.2 / H1481: recovery-state predicate (declined payment / expired
        // promise). When cabinet_hybrid is OFF the resolver still runs so
        // telemetry mode is truthful once the flag flips without a second deploy.
        $recovery = app(RecoveryStateResolver::class)->resolve($user);
        $suppressOffers = $recovery->suppressOffers();

        $metrikaFirstCabinetAction = $this->emitDashboardTelemetry($user, $recovery, $debts->count());

        ['accessSelfService' => $accessSelfService, 'accessProfileSummary' => $accessProfileSummary]
            = $this->buildDashboardAccessProfileData($user, $courses->count());

        $canvasByCourseId = $this->buildDashboardTextbookCanvas($courses, $user);

        $viewData = compact(
            'courses',
            'canvasByCourseId',
            'nextLessonByCourseId',
            'metrikaFirstCabinetAction',
            'certificates',
            'pranaTransactions',
            'pranaRewards',
            'pranaLeaderboard',
            'pranaLeaderboards',
            'gamificationBoards',
            'badges',
            'pranaPerks',
            'pranaRedemptions',
            'pranaReasons',
            'debts',
            'debtsByCourseId',
            'paidUntilByCourseId',
            'debtPayOptions',
            'trialLessons',
            'guestSeatCatalogue',
            'guestSeatsEnabled',
            'guestRecordings',
            'onboarding',
            'homeworkAlerts',
            'subscriberMagnets',
            'continueLearningAction',
            'recovery',
            'suppressOffers',
            'accessSelfService',
            'accessProfileSummary',
        );

        $viewData = array_merge($viewData, $this->buildDashboardClubAndProgrammeData($user));
        $viewData = array_merge($viewData, $this->buildDashboardWaitlistData($user));

        // H5134 — секция «Избранное» в кабинете (сердечки). Flag OFF → пустая
        // коллекция, кабинет байт-стабилен; заголовок рисует partial по флагу.
        $favorites = collect();
        if (config('features.course_favorites', false)) {
            $favoriteRows = CourseFavorite::query()
                ->where('user_id', $user->id)
                ->with(['course:id,slug,title,is_visible'])
                ->orderByDesc('id')
                ->get();
            $favoriteWaitlistTitles = CourseWaitlistItem::query()
                ->whereIn('slug', $favoriteRows->pluck('waitlist_slug')->filter()->all())
                ->pluck('course_title', 'slug');
            $favorites = $favoriteRows->map(fn (CourseFavorite $favorite): object => (object) [
                'id' => $favorite->id,
                'heartKey' => $favorite->heartKey(),
                'title' => $favorite->course?->title
                    ?? $favoriteWaitlistTitles[$favorite->waitlist_slug]
                    ?? (string) $favorite->waitlist_slug,
                'url' => $favorite->course && $favorite->course->is_visible
                    ? route('shop.course.show', $favorite->course->slug)
                    : null,
                'createdAt' => $favorite->created_at,
            ]);
        }
        $viewData['favorites'] = $favorites;

        // Phase 1 hybrid chassis (H1481): job-named shell + today band + recovery.
        // Flag OFF → byte-stable legacy dashboard (recovery vars unused there).
        if (config('features.cabinet_hybrid')) {
            $nearestLive = $this->nearestLiveForUser($user);
            $viewData['nearestLive'] = $nearestLive;
            $viewData['todayBand'] = $this->buildTodayBand(
                $continueLearningAction,
                $nearestLive,
                $homeworkAlerts,
                $recovery,
            );

            return view('student.hybrid.home', $viewData);
        }

        return view('student.dashboard', $viewData);
    }

    /**
     * «Записи» (hybrid job-nav). Phase 2: ownership shelves + rail + offer (H1572).
     */
    public function library()
    {
        abort_unless((bool) config('features.cabinet_hybrid'), 404);

        $user = auth()->user();
        // С 01-12 библиотека — часть «Оптимального»; до даты поведение прежнее.
        // Вместо 403 — страница апгрейда (ADR-0018 п.7): в день запуска голый
        // запрет читается как поломка, а не как тариф.
        $entitlement = app(ClubEntitlement::class);

        if (app(ThreeTierOffer::class)->enabled()) {
            // H8790: в трёхплановом контуре библиотека — архивная поверхность.
            // Шикша без отдельного архивного продукта и без реально купленного
            // обычного курса сюда не проходит, независимо от Ladder V2.
            if (! $entitlement->canOpenLibrary($user)) {
                return redirect()->route('membership.upgrade', ['from' => 'library']);
            }
        } elseif (app(LadderV2::class)->active() && ! $entitlement->allows($user, 'library')) {
            return redirect()->route('membership.upgrade', ['from' => 'library']);
        }
        $recovery = app(RecoveryStateResolver::class)->resolve($user);
        $catalog = app(RecordingsCatalog::class)->forUser($user);
        $suppressOffers = $recovery->suppressOffers();

        // Server-side shelf impressions (one event per non-empty shelf).
        $telemetry = app(CabinetTelemetry::class);
        foreach ($catalog['shelves'] as $shelf => $cards) {
            if ($cards->isNotEmpty()) {
                $telemetry->emit(
                    user: $user,
                    event: ActivityEvent::LIBRARY_SHELF_VIEW,
                    data: ['shelf' => $shelf, 'n' => $cards->count()],
                    request: request(),
                );
            }
        }

        $ownershipOffer = $suppressOffers ? null : $catalog['ownership_offer'];
        if ($ownershipOffer) {
            $telemetry->emit(
                user: $user,
                event: ActivityEvent::OFFER_IMPRESSION,
                data: [
                    'kind' => 'ownership',
                    'course_id' => $ownershipOffer->course->id,
                    'eligibility' => 'progress_gated',
                    'state' => $recovery->mode(),
                ],
                request: request(),
            );
        }

        // Действующий период — для строки «Подписка» вместо «скоро · осень 2026».
        $membership = app(ClubEntitlement::class)->enabled()
            ? app(ClubMembershipService::class)->activeFor($user)
            : null;

        return view('student.hybrid.library', [
            'recovery' => $recovery,
            'suppressOffers' => $suppressOffers,
            'shelves' => $catalog['shelves'],
            'guestRecordings' => app(GuestSeatRecordings::class)->forUser($user),
            'ownershipOffer' => $ownershipOffer,
            'lapses' => $catalog['lapses'],
            'membership' => $membership,
        ]);
    }

    /**
     * «Прогресс» (hybrid job-nav). Phase 3: grammar ladder + lighting (H1573).
     */
    public function progress()
    {
        abort_unless((bool) config('features.cabinet_hybrid'), 404);

        $user = auth()->user();
        $certificates = $user->certificates()->with('course')->orderByDesc('created_at')->get();
        $recovery = app(RecoveryStateResolver::class)->resolve($user);
        $suppressOffers = $recovery->suppressOffers();
        $ladder = app(GrammarLadder::class)->forUser($user);
        $ladderOffer = $suppressOffers ? null : $ladder['ladder_offer'];

        $telemetry = app(CabinetTelemetry::class);
        $telemetry->emit(
            user: $user,
            event: ActivityEvent::PATH_STATION_VIEW,
            data: [
                'n' => count($ladder['stations']),
                'lit' => count($ladder['lit_keys']),
                'mode' => $recovery->mode(),
            ],
            request: request(),
        );
        foreach ($ladder['lit_keys'] as $key) {
            $telemetry->emit(
                user: $user,
                event: ActivityEvent::PATH_STATION_LIT_IMPRESSION,
                data: ['station' => $key],
                request: request(),
            );
        }
        if ($ladderOffer) {
            $telemetry->emit(
                user: $user,
                event: ActivityEvent::OFFER_IMPRESSION,
                data: [
                    'kind' => 'ladder',
                    'to' => $ladderOffer->to_key,
                    'state' => $recovery->mode(),
                ],
                request: request(),
            );
        }

        return view('student.hybrid.progress', [
            'certificates' => $certificates,
            'recovery' => $recovery,
            'suppressOffers' => $suppressOffers,
            'stations' => $ladder['stations'],
            'ladderOffer' => $ladderOffer,
            'litKeys' => $ladder['lit_keys'],
        ]);
    }

    /**
     * «Оплата и доступ» (hybrid job-nav). Feeds R29.2 recovery CTA.
     */
    public function access()
    {
        abort_unless((bool) config('features.cabinet_hybrid'), 404);

        $user = auth()->user();
        $debtsService = app(StudentDebtsService::class);
        $debts = $debtsService->forUser($user);
        $debtsByCourseId = $debts->keyBy('course_id');
        $debtPayResolver = app(DebtPaymentResolver::class);
        $debtPayOptions = $debts->mapWithKeys(
            fn ($d) => [$d->course_id => $debtPayResolver->optionsFor($d, $user)]
        );
        $recovery = app(RecoveryStateResolver::class)->resolve($user);

        // «Продление» (MG 12-10-2026): курсы без долга, где следующий блок уже
        // можно оплатить самому. Курсы — та же выборка, что на «Сегодня»
        // (is_active + группы студента), чтобы обе страницы говорили одно.
        $courses = Course::query()
            ->where('is_active', true)
            ->whereHas('groups', fn ($query) => $query->whereIn('groups.id', $user->groups->pluck('id')))
            ->get(['id', 'title']);
        $renewals = $debtsService->paidUntilForUser($user, $courses->pluck('id'))
            ->reject(fn ($p) => $debtsByCourseId->has($p->course_id))
            ->filter(fn ($p) => ! empty($p->next_block_pay))
            ->map(fn ($p) => (object) [
                'courseTitle' => $courses->find($p->course_id)?->title ?? 'Курс',
                'paidBlock' => $p->block,
                'deadline' => $p->next_payment_deadline,
                'pay' => $p->next_block_pay,
            ])
            ->values();

        // Access page is always offer-suppressed (R2 / B v2 access.html).
        return view('student.hybrid.access', [
            'debts' => $debts,
            'debtPayOptions' => $debtPayOptions,
            'recovery' => $recovery,
            'suppressOffers' => true,
            'renewals' => $renewals,
        ]);
    }

    /**
     * R29.1 «Сегодня» composite band: continue + nearest live + homework rework
     * (third element only when homework was returned for revision).
     *
     * @param  array<string, mixed>  $continueLearningAction
     * @param  Collection<int, HomeworkSubmission>  $homeworkAlerts
     * @return array{continue: ?array, live: ?array, homework: ?array}
     */
    private function buildTodayBand(
        array $continueLearningAction,
        ?array $nearestLive,
        $homeworkAlerts,
        RecoveryState $recovery,
    ): array {
        // In recovery, the banner owns the primary CTA — continue band still
        // surfaces owned learning, but never a debt-upsell kind.
        $continue = $continueLearningAction;
        if ($recovery->active && ($continue['kind'] ?? null) === 'debt') {
            $continue = null;
        }

        $homework = null;
        $hw = $homeworkAlerts->first();
        if ($hw) {
            $homework = [
                'kind' => 'homework_rework',
                'title' => 'Доработать домашнее',
                'body' => $hw->course->title ?? 'Курс',
                'meta' => $hw->lesson->title ?? null,
                'cta' => [
                    'label' => 'Открыть урок',
                    'url' => route('student.lesson', [$hw->course->slug, $hw->lesson->id]),
                    'method' => 'GET',
                ],
            ];
        }

        return [
            'continue' => $continue,
            'live' => $nearestLive,
            'homework' => $homework,
        ];
    }

    /**
     * Nearest upcoming live class the student can attend (owned group membership).
     *
     * @return array{title: string, meta: string, start: Carbon, url: string}|null
     */
    private function nearestLiveForUser($user): ?array
    {
        $groupIds = $user->groups->pluck('id');
        if ($groupIds->isEmpty()) {
            return null;
        }

        $event = Schedule::with(['course', 'group'])
            ->when(
                ! app(ScheduleGate::class)->staffSeesEveryClass($user),
                fn ($query) => $query->visibleInStudentCabinet(),
            )
            ->whereIn('group_id', $groupIds)
            ->where(function ($query) {
                $query->where('end', '>=', now())
                    ->orWhere(function ($q) {
                        $q->where(fn ($end) => $end->whereNull('end')->orWhereColumn('end', '<=', 'start'))
                            ->where('start', '>=', now()->subHours(Schedule::DEFAULT_DURATION_HOURS));
                    });
            })
            ->orderBy('start')
            ->first();

        if (! $event) {
            return null;
        }

        $tz = $user->effectiveTimezone() ?? config('app.timezone');
        $localStart = $event->start->copy()->timezone($tz);
        $day = $localStart->isToday() ? 'Сегодня' : $localStart->translatedFormat('d F');
        $when = $day.', '.Timezone::render($event->start->copy(), $tz);

        return [
            'title' => filled($event->title) ? $event->title : ($event->course->title ?? 'Живое занятие'),
            'meta' => $when.($event->group ? ' · '.$event->group->name : ''),
            'start' => $event->start,
            'url' => route('student.calendar'),
        ];
    }

    /**
     * Верхний блок кабинета: одно главное действие, без изменения доступов/оплат.
     */
    private function buildContinueLearningAction(
        $courses,
        $nextLessonByCourseId,
        array $completedLessonIds,
        $debts,
        $debtPayOptions,
        $trialLessons,
        $homeworkAlerts,
    ): array {
        foreach ($debts as $debt) {
            $opts = $debtPayOptions[$debt->course_id] ?? null;
            $cta = is_array($opts) ? $this->continueLearningDebtCta($opts, $debt) : null;

            if ($cta !== null) {
                $action = [
                    'kind' => 'debt',
                    'title' => 'Нужно действие по оплате',
                    'body' => $debt->course->title ?? 'Курс',
                    'meta' => $this->continueLearningDebtMeta($debt),
                    'cta' => $cta,
                ];

                // features.debt_pay_per_block: основная кнопка платит всё разом,
                // рядом — ссылка на поблочные кнопки на «Оплата и доступ».
                if (config('features.debt_pay_per_block')
                    && ($opts['type'] ?? null) === 'tariff'
                    && count($opts['blocks'] ?? []) >= 2) {
                    $action['per_block_url'] = route('student.access').'#debt-course-'.$debt->course_id;
                }

                return $action;
            }
        }

        $homework = $homeworkAlerts->first();
        if ($homework) {
            return [
                'kind' => 'homework',
                'title' => 'Домашнее задание вернулось на доработку',
                'body' => $homework->course->title ?? 'Курс',
                'meta' => $homework->lesson->title ?? null,
                'cta' => [
                    'label' => 'Открыть урок',
                    'url' => route('student.lesson', [$homework->course->slug, $homework->lesson->id]),
                    'method' => 'GET',
                ],
            ];
        }

        $trial = $trialLessons->first();
        if ($trial) {
            return [
                'kind' => 'trial',
                'title' => 'Открыто пробное занятие',
                'body' => $trial->course->title,
                'meta' => $trial->lesson->title,
                'cta' => [
                    'label' => 'Перейти к занятию',
                    'url' => route('student.lesson', [$trial->course->slug, $trial->lesson->id]),
                    'method' => 'GET',
                ],
            ];
        }

        foreach ($courses as $course) {
            $lesson = $nextLessonByCourseId->get($course->id);
            if (! $lesson) {
                continue;
            }

            $totalLessons = $course->lessons->count();
            $completedLessons = $course->lessons
                ->filter(fn (Lesson $courseLesson) => in_array($courseLesson->id, $completedLessonIds, true))
                ->count();
            $percent = $totalLessons > 0 ? (int) round(($completedLessons / $totalLessons) * 100) : 0;

            return [
                'kind' => 'lesson',
                'title' => 'Продолжить обучение',
                'body' => $course->title,
                'meta' => $lesson->title,
                'progress' => $percent,
                'cta' => [
                    'label' => $percent > 0 ? 'Продолжить' : 'Начать обучение',
                    'url' => route('student.lesson', [$course->slug, $lesson->id]),
                    'method' => 'GET',
                ],
            ];
        }

        $visualContinue = $this->continueLearningVisualDcs(auth()->user());
        if ($visualContinue !== null) {
            return $visualContinue;
        }

        $firstCourse = $courses->first();
        if ($firstCourse) {
            return [
                'kind' => 'completed',
                'title' => 'Все доступные уроки пройдены',
                'body' => $firstCourse->title,
                'meta' => 'Можно вернуться к материалам курса.',
                'cta' => [
                    'label' => 'Открыть курс',
                    'url' => route('student.course', $firstCourse->slug),
                    'method' => 'GET',
                ],
            ];
        }

        return [
            'kind' => 'empty',
            'title' => 'Пока нет доступных курсов',
            'body' => 'Посмотрите каталог и выберите подходящий курс.',
            'meta' => null,
            'cta' => [
                'label' => 'Перейти в каталог',
                'url' => route('shop.index'),
                'method' => 'GET',
            ],
        ];
    }

    /**
     * H2482 — resume a started VisualDCS object when no next lesson is waiting.
     * Never outranks debt / homework / trial / next lesson.
     *
     * @return array<string, mixed>|null
     */
    private function continueLearningVisualDcs($user): ?array
    {
        if (! $user) {
            return null;
        }
        $anyFlag = config('features.visualdcs_verb')
            || config('features.visualdcs_nominal')
            || config('features.visualdcs_passage');
        if (! $anyFlag || ! VisualDcsEntitlement::hasFullAccess($user)) {
            return null;
        }

        $latest = app(ExternalLearningProgressService::class)->latestForUser($user);
        if (! $latest) {
            return null;
        }

        $flag = (string) (config('visualdcs.flag_by_surface.'.$latest->surface) ?? '');
        if ($flag === '' || ! config('features.'.$flag, false)) {
            return null;
        }

        return [
            'kind' => 'visualdcs',
            'title' => 'Продолжить тренажёр',
            'body' => match ($latest->surface) {
                'verb' => 'Глагол',
                'nominal' => 'Имя',
                default => 'Пассаж',
            },
            'meta' => $latest->object_id,
            'cta' => [
                'label' => 'Продолжить',
                'url' => route('student.visualdcs.show', [
                    $latest->surface,
                    rawurlencode($latest->object_id),
                ]),
                'method' => 'GET',
            ],
        ];
    }

    private function continueLearningDebtCta(array $opts, object $debt): ?array
    {
        if (($opts['type'] ?? null) === 'arrangement') {
            if (! empty($opts['next'])) {
                return [
                    'label' => 'Оплатить следующий взнос',
                    'url' => $opts['next']['url'],
                    'method' => 'POST',
                ];
            }

            if (! empty($opts['whole'])) {
                return [
                    'label' => 'Погасить всё',
                    'url' => $opts['whole']['url'],
                    'method' => 'POST',
                ];
            }
        }

        if (($opts['type'] ?? null) === 'tariff') {
            // 17-12-2026: тарифы, закрытые гейтом (блок 13+ Бюлера без «Шикши»),
            // не предлагаем — кнопка возвращала на эту же страницу с отказом.
            // Закрыто всё — ведём на карточку долга: там пояснение и план.
            $gate = $opts['club_gate'] ?? null;
            $wholeOpen = ! is_array($gate) || empty($gate['whole']);
            $gatedBlocks = is_array($gate) ? array_map('intval', $gate['blocks'] ?? []) : [];
            $openBlocks = array_values(array_filter(
                $opts['blocks'] ?? [],
                fn (array $b) => ! in_array((int) $b['number'], $gatedBlocks, true),
            ));

            if ($wholeOpen && ! empty($opts['full'])) {
                return [
                    'label' => 'Оплатить курс',
                    'url' => $opts['full']['url'],
                    'method' => 'GET',
                ];
            }

            if ($wholeOpen && ! empty($opts['bundle'])) {
                return [
                    'label' => config('features.debt_pay_per_block') ? 'Оплатить все блоки' : 'Оплатить блоки',
                    'url' => $opts['bundle']['url'],
                    'method' => 'POST',
                ];
            }

            if (! empty($openBlocks[0])) {
                return [
                    'label' => 'Оплатить блок №'.$openBlocks[0]['number'],
                    'url' => $openBlocks[0]['url'],
                    'method' => 'GET',
                ];
            }

            if (! empty($opts['blocks'])) {
                return [
                    'label' => 'Как оплатить',
                    'url' => route('student.access').'#debt-course-'.$debt->course_id,
                    'method' => 'GET',
                ];
            }
        }

        if (($opts['type'] ?? null) !== 'none') {
            return [
                'label' => 'Открыть долги',
                'url' => '#debts',
                'method' => 'TAB',
            ];
        }

        return null;
    }

    private function continueLearningDebtMeta(object $debt): ?string
    {
        $parts = [];

        // Договорённость/рассрочка: сумма и дата живут на promise, а не в
        // tariff-debt_amount (часто пустой при чистой «договорённости» без
        // block-долга) — иначе CTA «Оплатить следующий взнос» без суммы.
        if (! empty($debt->has_arrangement) && $debt->promise) {
            if ($debt->promise->promised_at) {
                $parts[] = 'до '.$debt->promise->promised_at->format('d.m.Y');
            }
            $amount = $debt->promise->amount !== null
                ? (float) $debt->promise->amount
                : (! empty($debt->plan_remaining) ? (float) $debt->plan_remaining : null);
            if ($amount !== null && $amount > 0) {
                $parts[] = number_format($amount, 0, '.', ' ').' ₽';
            }

            return $parts ? implode(' · ', $parts) : null;
        }

        if (! empty($debt->debt_label)) {
            $parts[] = $debt->debt_label;
        }
        if (! empty($debt->debt_amount)) {
            $parts[] = ($debt->debt_amount_approximate ? '≈ ' : '').number_format((float) $debt->debt_amount, 0, '.', ' ').' ₽';
        }
        if (empty($parts) && ! empty($debt->plan_remaining)) {
            $parts[] = number_format((float) $debt->plan_remaining, 0, '.', ' ').' ₽ осталось по графику';
        }

        return $parts ? implode(' · ', $parts) : null;
    }

    private function buildDashboardAccessProfileData($user, int $courseCount): array
    {
        $accessSelfService = (bool) config('features.access_self_service', false);
        $accessProfileSummary = $accessSelfService
            ? app(AccessDiagnosticsService::class)->profileSummary($user, $courseCount)
            : null;

        return compact('accessSelfService', 'accessProfileSummary');
    }

    private function buildDashboardClubAndProgrammeData($user): array
    {
        // H2644: клубная полка и карточка членства. Оба ключа ВСЕГДА определены —
        // партиалы решают по ним, рисовать ли себя; при выключенном флаге это
        // null + пустая коллекция, и кабинет остаётся байт-стабильным.
        $clubEntitlement = app(ClubEntitlement::class);
        $clubMembership = $clubEntitlement->enabled()
            ? app(ClubMembershipService::class)->activeFor($user)
            : null;
        $clubShelf = $clubEntitlement->shelfFor($user);

        // H2441: Hindi programme playlist card. Null when flag OFF so classic
        // cabinet stays inert; the page itself never requires cabinet_hybrid.
        $hindiPlaylistService = app(HindiProgrammePlaylist::class);
        $hindiPlaylist = $hindiPlaylistService->enabled()
            ? $hindiPlaylistService->summaryFor($user)
            : null;
        $hindiTeacherBrief = $hindiPlaylistService->teachesHindi($user)
            ? HindiProgrammePlaylist::TEACHER_BRIEF_URL
            : null;

        return compact('clubMembership', 'clubShelf', 'hindiPlaylist', 'hindiTeacherBrief');
    }

    private function buildDashboardTextbookCanvas($courses, $user): array
    {
        // H4435 (MG 08-09): канва по курсам-учебникам — позиция студента и
        // курсор группы. Две шкалы раздельно: наши занятия vs уроки учебника.
        $canvasByCourseId = [];
        foreach ($courses as $course) {
            $family = TextbookScale::courseFamilyPublic((string) $course->title);
            if ($family === null) {
                continue;
            }
            $total = TextbookScale::families()[$family]['total'];
            $lessons = Lesson::where('course_id', $course->id)
                ->whereNotNull('lesson_date')->orderBy('lesson_date')->get();
            $groupCursor = TextbookScale::cursor($lessons, $family);

            // Позиция студента: записи уроков до даты его последнего факта в одной из групп курса.
            $studentCursor = 0;
            $groupSchedules = Schedule::query()
                ->whereIn('group_id', $course->groups->modelKeys())
                ->select('id');
            $fact = $user->attendances()
                ->whereIn('schedule_id', $groupSchedules)
                ->latest('created_at')->first();
            if ($fact) {
                $factDay = $fact->created_at->copy()->startOfDay();
                $studentCursor = TextbookScale::cursor(
                    $lessons->filter(fn ($l) => $l->lesson_date !== null && $l->lesson_date->startOfDay()->lte($factDay)),
                    $family,
                );
            }

            $canvasByCourseId[$course->id] = [
                'family' => $family,
                'total' => $total,
                'group' => $groupCursor,
                'student' => $studentCursor,
            ];
        }

        return $canvasByCourseId;
    }

    private function buildDashboardWaitlistData($user): array
    {
        // Список ожидания (MG 31-08-2026, H3815): строки для голосования в
        // кабинете. Flag OFF → пустая коллекция, кабинет байт-стабилен.
        $waitlistItems = config('features.waitlist_voting', false)
            ? CourseWaitlistItem::query()
                ->where('is_listed', true)
                ->whereNotIn('status', [CourseWaitlistItem::STATUS_CLOSED, CourseWaitlistItem::STATUS_SCHEDULED])
                ->orderBy('sort_order')->orderBy('id')
                ->withCount(['votes as voted_by_me' => fn ($q) => $q->where('user_id', $user->id)])
                ->withCount('votes')
                ->get()
            : collect();

        // Окна доступности (26-11-2026): новые офферы со слотом вне окон
        // студенту не показываем. Купленное и текущее обучение не трогаем —
        // фильтр применяется только к строкам списка ожидания.
        if (config('features.availability_windows') && $waitlistItems->isNotEmpty()) {
            $gate = app(StudentAvailability::class);
            $waitlistItems = $waitlistItems->filter(
                fn ($item) => $gate->allowsSlot($user, $item->slot)
            )->values();
        }

        // H4206: моё пожелание времени по каждой строке («Голос учтён · утром»).
        $waitlistMyPrefs = $waitlistItems->isNotEmpty()
            ? WaitlistVote::query()
                ->where('user_id', $user->id)
                ->whereIn('course_waitlist_item_id', $waitlistItems->modelKeys())
                ->pluck('slot_preference', 'course_waitlist_item_id')
            : collect();

        return compact('waitlistItems', 'waitlistMyPrefs');
    }

    private function emitDashboardTelemetry($user, $recovery, int $debtsCount): bool
    {
        // Baseline-телеметрия ремейка (H962, спека §4). mode: normal|recovery.
        // Метрика first_cabinet_action (MG 18-09): флаг считается ЗДЕСЬ, до
        // эмита — emitFirstCabinetAction срабатывает внутри
        // CabinetTelemetry::emit, поэтому «события ещё нет» в этой точке
        // означает, что ЭТА загрузка — первое действие студента в кабинете
        // (маркер в view стреляет goal ровно один раз; truth по-прежнему
        // в activity_events). Возврат идёт в $viewData — в compact() ниже.
        $metrikaFirstCabinetAction = ! app(FunnelTelemetry::class)->hasFirstCabinetAction($user);

        app(CabinetTelemetry::class)->emit(
            user: $user,
            event: ActivityEvent::CABINET_HOME_VIEW,
            data: [
                'mode' => $recovery->mode(),
                'debts' => $debtsCount,
                'reason' => $recovery->reason,
            ],
            request: request(),
        );

        return $metrikaFirstCabinetAction;
    }

    private function loadDashboardCourseData($user): array
    {
        // БЫЛО: where('is_visible', true) — ломало доступ при скрытии с витрины
        // СТАЛО: фильтруем по is_active (видимость в ЛК). Кому какие курсы открыты —
        // Course::scopeOpenInCabinet (группы студента; персоналу с доступом к
        // архиву — ещё и все активные курсы с уроками).
        // Уроки тянем упорядоченными (sort_order→created_at) с group_id/title —
        // нужно и для прогресс-бара, и для «следующего урока» в карточке (без N+1).
        $courses = Course::query()
            ->openInCabinet($user)
            ->with(['lessons' => function ($query) use ($user) {
                // A draft is not a next lesson for a student: use the same release scope as course pages.
                $query->releasedTo($user)
                    ->select('id', 'course_id', 'title', 'group_id', 'sort_order', 'created_at')
                    ->orderBy('sort_order')
                    ->orderBy('created_at');
            }])
            ->get();

        // Прогресс и «следующий урок» должны считаться по той же выборке,
        // которую студент видит на странице курса: опубликованные, его потока
        // (кроме клубного доступа, открывающего запись целиком) и без платных
        // бюлеровских страниц, недоступных без членства.
        $club = app(ClubEntitlement::class);
        $buhlerOnly = app(BuhlerMembersOnlyLessons::class);
        foreach ($courses as $course) {
            $visible = $course->lessons;
            if (! $club->coversCourse($user, $course)) {
                $visible = $visible->filter(fn (Lesson $lesson): bool => $lesson->isVisibleToGroupsOf($user));
            }
            $course->setRelation('lessons', $buhlerOnly->filter($visible, $user)->values());
        }

        // «Следующий урок» для карточки курса: первый по порядку доступный студенту
        // (по группе) и ещё не пройденный урок. null = всё пройдено либо доступных нет.
        $completedLessonIds = $user->completedLessons->pluck('id')->all();
        $nextLessonByCourseId = $courses->mapWithKeys(fn (Course $course) => [
            $course->id => $course->lessons->first(
                fn (Lesson $lesson) => $lesson->isVisibleToGroupsOf($user)
                    && ! in_array($lesson->id, $completedLessonIds, true)
            ),
        ]);

        return compact('courses', 'nextLessonByCourseId', 'completedLessonIds');
    }

    private function loadDashboardDebtsData($user, $courses): array
    {
        $debtsService = app(StudentDebtsService::class);
        $debts = $debtsService->forUser($user);
        $debtsByCourseId = $debts->keyBy('course_id');

        // «Оплачено до»: положительная сводка (блок/дата) для курсов без долга —
        // отвечает на «сколько оплатил и до какого момента я покрыт».
        $paidUntilByCourseId = $debtsService->paidUntilForUser($user, $courses->pluck('id'));

        // Варианты самостоятельной оплаты долга (self-service): тариф-ссылки для
        // «не продлил», следующий платёж / погасить всё — для рассрочки.
        $debtPayResolver = app(DebtPaymentResolver::class);
        $debtPayOptions = $debts->mapWithKeys(fn ($d) => [$d->course_id => $debtPayResolver->optionsFor($d, $user)]);

        return compact('debts', 'debtsByCourseId', 'paidUntilByCourseId', 'debtPayOptions');
    }

    private function loadDashboardGamificationData($user): array
    {
        $certificates = $user->certificates()
            ->with('course')
            ->orderBy('created_at', 'desc')
            ->get();

        $pranaTransactions = $user->pranaTransactions()->limit(30)->get();
        // Сами числа наград админ редактирует в админке → читаем через PranaSettings,
        // иначе панель «Как заработать прану» расходится с тем, что реально начисляет
        // PranaService::award. Лейблы (reasons) не редактируются — оставляем config.
        $pranaRewards = PranaSettings::allRewards();
        $pranaReasons = config('prana.reasons', []);

        // Таблица лидеров: Week / Month / All Time (Memrise-аналог, H2051).
        $pranaLeaderboards = PranaLeaderboard::rowsByPeriod(10, $user->id);
        $pranaLeaderboard = $pranaLeaderboards['all']; // BC for partials/tests
        // H2054 — multi-board gamification (prana / SRS / lila / Memrise import / combined).
        // Disabled boards drop out via config/leaderboards.php enabled flags.
        $limit = (int) config('leaderboards.limit', 10);
        $gamificationBoards = app(LeaderboardService::class)->allEnabledBoards($limit, $user->id);
        // Бейджи (достижения) — вычисляются из сигналов прогресса/праны.
        $badges = Badges::for($user);
        // Магазин праны (spend-sink): активные перки + последние покупки студента.
        $pranaPerks = PranaPerk::shownInShop()->get();
        $pranaRedemptions = PranaRedemption::where('user_id', $user->id)
            ->latest()->limit(5)->get();

        return compact(
            'certificates',
            'pranaTransactions',
            'pranaRewards',
            'pranaReasons',
            'pranaLeaderboards',
            'pranaLeaderboard',
            'gamificationBoards',
            'badges',
            'pranaPerks',
            'pranaRedemptions',
        );
    }

    private function loadDashboardOnboardingAndHomeworkAlerts($user): array
    {
        // Чеклист первых шагов (P0-онбординг). Карточку показываем, пока не все
        // шаги выполнены — см. partial onboarding-checklist.
        $onboarding = OnboardingChecklist::for($user);

        // Ответы преподавателя, требующие действия студента (работа возвращена на
        // доработку) — чтобы он узнал сразу в кабинете, а не только из письма.
        $homeworkAlerts = $user->homeworkSubmissions()
            ->needsStudentRevision()
            ->with(['lesson:id,course_id,title', 'course:id,slug,title'])
            ->latest('reviewed_at')
            ->get()
            ->filter(fn ($s) => $s->lesson && $s->course)
            ->values();

        return compact('onboarding', 'homeworkAlerts');
    }

    private function loadDashboardTrialLessons($user, $courses)
    {
        // Отдельно открытые уроки (например, оплаченное пробное занятие): курсы, к
        // которым нет полного доступа по группам, но есть персональный grant на урок.
        return LessonAccessGrant::query()
            ->where('user_id', $user->id)
            ->active()
            ->whereNotIn('course_id', $courses->pluck('id')->all())
            ->with(['lesson:id,course_id,title,lesson_date', 'course:id,slug,title'])
            ->get()
            ->filter(fn (LessonAccessGrant $g) => $g->lesson && $g->course)
            ->values();
    }

    /**
     * Каталог гостевых мест: «Бесплатное знакомство» — курсы, куда можно один раз
     * прийти на живое занятие (флаг courses.guest_visit_enabled).
     *
     * Одна карточка на курс: ближайшее доступное занятие. Курс пропадает из
     * каталога, когда право на него израсходовано (или место уже занято), когда
     * на занятии не осталось гостевых мест, и когда студент и так учится на этом
     * курсе. Уже занятые места живут в календаре, а не здесь.
     *
     * @return array{guestSeatCatalogue: Collection<int, array{course: Course, schedule: Schedule, seats_left: int|null}>, guestSeatsEnabled: bool}
     */
    private function loadDashboardGuestSeats($user, $courses): array
    {
        if (! config('features.cross_course_guest_seats', false)) {
            return ['guestSeatCatalogue' => collect(), 'guestSeatsEnabled' => false];
        }

        // Блок — только для тех, кто уже покупал курсы (бесплатные не в счёт).
        // Не покупавшим не показываем даже пустую витрину и не тратим запросы.
        if (! app(GuestSeatEligibility::class)->canSelfBook($user)) {
            return ['guestSeatCatalogue' => collect(), 'guestSeatsEnabled' => false];
        }

        $groupIds = $user->groups->pluck('id')->all();
        $courseIds = $courses->pluck('id')->all();
        $horizon = now()->addDays((int) config('cross_course_access.catalogue_horizon_days', 21));
        $capacity = (int) config('cross_course_access.max_guests_per_session', 0);
        $limit = (int) config('cross_course_access.per_course_limit', 1);

        $schedules = Schedule::query()
            ->with(['course:id,slug,title,image_path', 'group:id,name'])
            ->whereHas('course', function ($q) {
                $q->where('guest_visit_enabled', true)->where('is_active', true);
            })
            ->whereNotIn('course_id', $courseIds)
            ->where(function ($query) {
                // Только то, что ещё не закончилось и не слишком далеко.
                $query->where('end', '>=', now())
                    ->orWhere(function ($q) {
                        $q->whereNull('end')
                            ->where('start', '>=', now()->subHours(Schedule::DEFAULT_DURATION_HOURS));
                    });
            })
            ->where('start', '<=', $horizon)
            ->withCount(['accessGrants as active_guests' => fn ($q) => $q->active()])
            ->orderBy('start')
            ->limit(120)
            ->get();

        // Свои занятия (и общие без группы) в каталог не попадают: туда и так можно.
        $schedules = $schedules->reject(function (Schedule $schedule) use ($groupIds) {
            return $schedule->group_id === null || in_array($schedule->group_id, $groupIds, true);
        });

        $catalogue = collect();

        foreach ($schedules as $schedule) {
            $course = $schedule->course;
            if (! $course instanceof Course) {
                continue;
            }

            if ($catalogue->has($course->id)) {
                continue;
            }

            if ($limit > 0 && ScheduleAccessGrant::selfServiceUsedForCourse($user, $course) >= $limit) {
                continue;
            }

            $taken = (int) ($schedule->active_guests ?? 0);
            if ($capacity > 0 && $taken >= $capacity) {
                continue;
            }

            $catalogue->put($course->id, [
                'course' => $course,
                'schedule' => $schedule,
                'seats_left' => $capacity > 0 ? max(0, $capacity - $taken) : null,
            ]);
        }

        $pool = $catalogue
            ->take((int) config('cross_course_access.catalogue_limit', 12))
            ->values();

        // Еженедельная ротация (решение владельца продукта): в блоке постоянно
        // ровно N курсов, но каждую неделю — разные из пула включённых в админке
        // (`courses.guest_visit_enabled`). Сдвиг детерминированный (ISO-неделя) и
        // одинаковый для всех студентов: внутри недели набор стабилен, на
        // следующей — сдвинут на один курс. 0 = без ротации (весь пул).
        $weeklyLimit = (int) config('cross_course_access.catalogue_weekly_limit', 2);

        if ($weeklyLimit > 0 && $pool->count() > $weeklyLimit) {
            $items = $pool->all();
            $offset = (int) now()->format('W') % count($items);
            $rotated = array_merge(array_slice($items, $offset), array_slice($items, 0, $offset));
            $pool = collect(array_slice($rotated, 0, $weeklyLimit));
        }

        return [
            'guestSeatCatalogue' => $pool,
            'guestSeatsEnabled' => true,
        ];
    }
}
