<?php

use App\Http\Controllers\Api\CourseFavoriteController;
use App\Http\Controllers\Api\GamesSrsOnboardingController;
use App\Http\Controllers\Api\GameTelemetryController;
use App\Http\Controllers\Api\LilaGateController;
use App\Http\Controllers\Api\PublicWaitlistController;
use App\Http\Controllers\BookClubController;
use App\Http\Controllers\BookClubShopController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\MarathonController;
use App\Http\Controllers\MaterialsController;
use App\Http\Controllers\MembershipCommerceController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MembershipUpgradeController;
use App\Http\Controllers\MiniCourseQuickEnrollController;
use App\Http\Controllers\PublicSchedulePageController;
use App\Http\Controllers\PublicWidgetController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\SrsController;
use App\Http\Controllers\StorefrontAnalyticsController;
use App\Http\Controllers\SubscriptionLandingController;
use App\Http\Controllers\TeacherPublicPageController;
use App\Http\Controllers\TrackedLinkController;
use App\Models\Course;
use App\Models\LandingPage;
use App\Models\Lesson;
use App\Models\Testimonial;
use App\Support\BeginnerPilotOffer;
use App\Support\TrajectoryPaths;
use Illuminate\Support\Facades\Route;

// Свежий CSRF-токен (анти-419 на чекауте: форма подтягивает токен текущей сессии перед сабмитом)
// throttle:30,1 (H1396 §4) — раньше единственный роут в web-группе БЕЗ троттла, тогда как
// у всех соседних чекаут-роутов он есть. С SESSION_DRIVER=file каждый безкукисный хит
// заставляет StartSession писать НОВЫЙ session-файл — то есть неаутентифицированный
// примитив заполнения диска/inode. 30/мин с запасом хватает легитимному анти-419 потоку
// (один хит на сабмит + обновление из bfcache), спам отсечён.
Route::get('/csrf-token', fn () => response()->json(['token' => csrf_token()]))
    ->middleware('throttle:30,1')
    ->name('csrf.token');

// Страница оформления заказа (Checkout)
Route::get('/checkout/{tariff}', [CheckoutController::class, 'show'])->name('checkout.show');

// --- НОВЫЕ РОУТЫ ДЛЯ ПРОМОКОДОВ ---
// throttle на apply — иначе публичный эндпоинт превращается в оракул для
// перебора валидных промокодов (по 10 попыток в минуту хватит легитимному юзеру).
Route::post('/checkout/{tariff}/promo', [CheckoutController::class, 'applyPromo'])
    ->middleware('throttle:10,1')
    ->name('checkout.promo');
// H5087 (remediation of H5046): throttle-паритет с applyPromo — анонимный POST
// без троттла минтит file-session на каждый безкукисный хит и гонит computeState
// SQL-фанаут на JSON-ветке (см. /csrf-token-комментарий выше).
Route::post('/checkout/{tariff}/promo/remove', [CheckoutController::class, 'removePromo'])
    ->middleware('throttle:10,1')
    ->name('checkout.promo.remove');

// Запрос «разбить оплату на части» (H1290) — уведомляет кураторов, план НЕ создаёт.
// throttle: каждый сабмит — сообщение в кураторский чат; 3 запросов за 10 минут
// хватает легитимному студенту (повторный сабмит после опечатки), спам отсечён.
Route::post('/checkout/{tariff}/installments', [CheckoutController::class, 'requestInstallments'])
    ->middleware('throttle:3,10')
    ->name('checkout.installments');

// 1. РЕДИРЕКТ (чтобы старые ссылки работали)
Route::get('/promo/{slug}', function ($slug) {
    return redirect('/'.$slug, 301);
});

// --- ГЛАВНАЯ И АВТОРИЗАЦИЯ ---

// --- ИЗМЕНЕННЫЙ РОУТ ГЛАВНОЙ СТРАНИЦЫ (ВИТРИНА) ---
Route::get('/', function () {
    // Берем только опубликованные курсы, по 9 на страницу.
    // is_listed=false (например, страница записи вебинара) в витрину не попадает.
    $landings = LandingPage::where('is_active', true)
        ->where('is_listed', true)
        ->paginate(9);

    // Открытые занятия для витринной карусели: отобраны вручную через флаг show_on_main
    // (фильтрация is_free + is_published сидит в Lesson::scopeShownOnMain).
    $openLessons = Lesson::shownOnMain()
        ->with('course:id,slug,title')
        ->latest('lesson_date')
        ->get();

    // Трёхшаговая траектория обучения в hero (H431, Phase 1 п.1) — резолвится
    // в реальные курсы по паттерну title, см. App\Support\TrajectoryPaths.
    $trajectorySteps = TrajectoryPaths::resolve();

    // Отзывы для proof-блока (H431, Phase 1 п.3) — та же общесайтовая полоса
    // избранных отзывов, что и в ShopController::index.
    $featuredTestimonials = Testimonial::featured()->latest('id')->limit(6)->get();

    return view('main', compact('landings', 'openLessons', 'trajectorySteps', 'featuredTestimonials'));
});

// Витрина магазина курсов
Route::get('/online', [ShopController::class, 'index'])->name('shop.index');

// --- ПРЕПОДАВАТЕЛИ ОРС (публичные страницы) ---
// Список карточек + страница каждого преподавателя. Контроллер сам отдаёт 404
// на выключенные/несуществующие слаги (page_enabled в Filament). Роуты живут
// здесь, а не после catch-all /{slug}: слаг включённого препода не должен
// уезжать в PromoController (лендинги без префикса).
Route::get('/prepodavately', [TeacherPublicPageController::class, 'index'])
    ->name('teachers.index');
Route::get('/prepodavately/{slug}', [TeacherPublicPageController::class, 'show'])
    ->where('slug', '[A-Za-z0-9\-]+')
    ->name('teachers.show');

// Короткие ссылки кампаний: UTM сохраняются в сессии, а каталог открывается
// без query string. Внешний текст и адресная строка не раскрывают разметку.
Route::get('/ga/{link}', TrackedLinkController::class)->name('tracked-link');

// Фильтры каталога словами в пути, без query string (H3xxx — /online?cat[0]=3
// читался как плохой SEO-слаг). Строгий where() значит порядок регистрации
// относительно /online/kursy/{slug} и т.п. не важен — совпадёт только
// настоящий facet-путь. Парсинг/канонизация: App\Support\ShopCatalogUrl.
Route::get('/online/{facets}', [ShopController::class, 'index'])
    ->where('facets', '(kategoriya|format|uroven|prepodavatel|poisk|poisk-tekst)(/.+)*')
    ->name('shop.index.facets');

// Клубное членство (H2645): публичный лендинг + прайсинг. Флаг
// features.club_membership проверяется в контроллере (404 до включения):
// страница не может жить раньше, чем контур H2644 реально выдаёт доступ
// за оплату. Цены читаются из тарифов курса `club` (Filament), не из Blade.
Route::get('/klub', [MembershipController::class, 'landing'])->name('membership.landing');

// Страница апгрейда (ADR-0018 п.7): сюда уводит capability-гейт вместо 403 на
// /library и /skill-drills. Цены и подписи — из тех же строк, что и на /klub.
Route::get('/klub/upgrade', MembershipUpgradeController::class)
    ->middleware('auth')
    ->name('membership.upgrade');

// Подписка «в записи» (H3916): публичный лендинг годовой подписки на архив
// факультативов. Флаг features.recorded_subscription проверяется в контроллере
// (404 до включения) — по тому же правилу, что и /klub.
Route::get('/podpiska-zapisi', SubscriptionLandingController::class)
    ->name('subscription.landing');
Route::get('/api/public/v1/autumn-membership', [MembershipCommerceController::class, 'feed'])
    ->name('membership.feed.v1');
Route::domain((string) config('membership.public_feed.samskrte_host'))
    ->get('/osen-2026', [MembershipCommerceController::class, 'samskrte'])
    ->name('membership.storefront.samskrte');
Route::domain((string) config('membership.public_feed.samskrtam_host'))
    ->get('/courses/autumn-2026', [MembershipCommerceController::class, 'samskrtam'])
    ->name('membership.storefront.samskrtam');
Route::get('/dvaram/private-archive/{archive}', [MembershipCommerceController::class, 'privateArchive'])
    ->middleware('auth')
    ->where('archive', 'yoga_sutras|soboleva_ayurveda|druzhinin_ayurveda')
    ->name('membership.private-archive');

// «С чего начать» — вводная страница новичка: лесенка продуктов + квиз подбора
// курса + уровни (H323, beginner on-ramp).
Route::get('/online/poprobovat', fn () => view('shop.beginner-pilot', [
    'offer' => BeginnerPilotOffer::forView(),
]))->name('beginner-pilot.show');

Route::get('/online/s-chego-nachat', [ShopController::class, 'start'])->name('shop.start');

// Текущий набор в новые онлайн-группы грамматики. Это не каталог: страница
// принимает заявку и сохраняет UTM-источник короткой ссылки в LeadController.
Route::view('/online/grammatika-gasuns', 'shop.grammar-gasuns')
    ->name('shop.grammar-gasuns');

// H2764 / R18 — путь через каталог (письмо/чтение → грамматика → тексты).
// Слаг /online/put: столкновений с существующими /online/* нет.
Route::get('/online/put', [ShopController::class, 'pathway'])->name('shop.pathway');

// H3834 — рубрика «Список ожидания» на витрине: голосуй за будущую группу —
// кворум голосов открывает оплату; оплаты к сроку — старт. Регистрируется ДО
// facet-пути /online/{facets} (тот матчит только свои префиксы, но роут
// конкретных слагов — надёжнее выше). Флаг waitlist_voting OFF → 404 в
// контроллере.
Route::get('/online/zhdun', [ShopController::class, 'waitlist'])->name('shop.waitlist');

// Голосование со витрины (H3834 follow-up, 01-09-2026): в api-группе нет
// EnsureFrontendRequestsAreStateful, сессионная кука не подхватывалась и
// контроллер всегда отвечал 401 auth_required даже залогиненному. В web-группе
// сессия + CSRF работают из коробки (токен в разметке страницы); auth-гейт,
// флаг waitlist_voting и троттлинг — в контроллере.
Route::post('/online/zhdun/vote', [PublicWaitlistController::class, 'vote'])
    ->middleware('throttle:10,1')
    ->name('shop.waitlist.vote');

// Отзыв голоса (MG 01-09-2026, «передумал») — та же web-группа: сессия + CSRF.
Route::post('/online/zhdun/unvote', [PublicWaitlistController::class, 'unvote'])
    ->middleware('throttle:10,1')
    ->name('shop.waitlist.unvote');

// H5134 — «Избранное» (сердечки, MG 17-09-2026): тот же контур, что голос
// ждуна — web-группа (сессия + CSRF), auth-гейт и флаг course_favorites в
// контроллере (OFF → 404, гость → 401). Отдельно от голоса: WaitlistVote не
// трогаем. Анти-шум: throttle 10,1; писем нет; PII не логируется.
Route::post('/favorites/toggle', [CourseFavoriteController::class, 'toggle'])
    ->middleware('throttle:10,1')
    ->name('shop.favorites.toggle');

Route::get('/favorites', [CourseFavoriteController::class, 'index'])
    ->middleware('throttle:10,1')
    ->name('shop.favorites.index');

// «Материалы» — журнальный хаб бесплатного контента над магазином (H387,
// паттерн Arzamas): статьи + бесплатные беседы + preview-уроки одной сеткой
// типизированных карточек. Блог остаётся на /s — здесь только агрегатор.
Route::get('/online/materialy', [MaterialsController::class, 'index'])->name('shop.materials');

// «Книжный клуб» — оплата доставки книг кампании planeta 219924 (H8195).
// Книги уже оплачены на кампании; за фича-флагом BOOK_CLUB_DELIVERY
// (дефолт OFF — контроллер отдаёт 404, прод-сборка не меняется).
Route::get('/knizhny-klub/dostavka', [BookClubController::class, 'show'])
    ->name('book-club.show');
Route::post('/knizhny-klub/dostavka', [BookClubController::class, 'submit'])
    ->middleware('throttle:10,1')
    ->name('book-club.submit');

// «Книжный клуб» — МАГАЗИН (H8412): книга «Школьные лекции» 1000 ₽ × N +
// доставка или самовывоз, без полей кампании planeta. Свой рубильник
// BOOK_CLUB_SHOP (дефолт OFF — контроллер отдаёт 404).
Route::get('/knizhny-klub/kupit', [BookClubShopController::class, 'show'])
    ->name('book-club.shop');
Route::post('/knizhny-klub/kupit', [BookClubShopController::class, 'submit'])
    ->middleware('throttle:10,1')
    ->name('book-club.shop.submit');

// «Консультация по онлайн-курсам ОРС» — 3-дневный диагностический марафон,
// верхний вход воронки (H440, Phase 1: landing + capture). Evergreen —
// личные дни-0..3 от day0_started_at, НЕ общий календарь потока.
Route::get('/online/konsultaciya', [MarathonController::class, 'show'])->name('marathon.show');
Route::post('/online/konsultaciya', [MarathonController::class, 'register'])->name('marathon.register');
// H471 Phase 4 — ₽500 «с проверкой» track checkout.
Route::post('/online/konsultaciya/pay', [MarathonController::class, 'pay'])->name('marathon.pay');
// H483 Phase 3b — Day 1/2 tap-choice recognition pages, keyed by the lead's
// existing magnet_token (no new token needed). Path uses Sanskrit dine
// (loc. sg. of diná «день»), not English day.
Route::get('/online/konsultaciya/dine/{day}/{token}', [MarathonController::class, 'day'])
    ->where('day', '[12]')->name('marathon.day');
Route::post('/online/konsultaciya/dine/{day}/{token}/complete', [MarathonController::class, 'completeDay'])
    ->where('day', '[12]')->name('marathon.day.complete');
// Legacy English /day/ → permanent redirect (Telegram links already sent).
Route::get('/online/konsultaciya/day/{day}/{token}', function (int $day, string $token) {
    return redirect()->route('marathon.day', ['day' => $day, 'token' => $token], 301);
})->where('day', '[12]');
Route::post('/online/konsultaciya/day/{day}/{token}/complete', function (int $day, string $token) {
    return redirect()->route('marathon.day.complete', ['day' => $day, 'token' => $token], 307);
})->where('day', '[12]');
// H445 Phase 2 — `deva` cohort level-quiz, layered on top of the intent-quiz.
// 404s for `zero` enrollments (MarathonController::levelQuiz()).
Route::get('/online/konsultaciya/level-quiz/{token}', [MarathonController::class, 'levelQuiz'])
    ->name('marathon.level-quiz');
Route::post('/online/konsultaciya/level-quiz/{token}/complete', [MarathonController::class, 'completeLevelQuiz'])
    ->name('marathon.level-quiz.complete');
Route::get('/online/konsultaciya/level-quiz/{token}/result', [MarathonController::class, 'levelQuizResult'])
    ->name('marathon.level-quiz.result');

// H445 Phase 5 — January `deva`-cohort landing (MG ruling 19-08-2026: slug
// `Janvar-27`, launch 13-01-2027). Separate show/register/pay trio, own
// route names — day()/completeDay()/levelQuiz() above stay SHARED (keyed by
// magnet_token, not by which landing created the enrollment).
Route::get('/online/Janvar-27', [MarathonController::class, 'showJanuary'])->name('marathon.january.show');
Route::post('/online/Janvar-27', [MarathonController::class, 'registerJanuary'])->name('marathon.january.register');
Route::post('/online/Janvar-27/pay', [MarathonController::class, 'payJanuary'])->name('marathon.january.pay');

// Быстрая запись на бесплатный мини-курс (ссылка VK-бота). Флаг
// features.mini_course_quick_enroll; OFF → 404 из контроллера.
Route::get('/k/podgotovitelnaya-gruppa-sanskrita/start', [MiniCourseQuickEnrollController::class, 'show'])
    ->name('mini-course.quick');
Route::post('/k/podgotovitelnaya-gruppa-sanskrita/start', [MiniCourseQuickEnrollController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('mini-course.quick.store');
Route::get('/k/podgotovitelnaya-gruppa-sanskrita/vhod/{token}', [MiniCourseQuickEnrollController::class, 'magic'])
    ->middleware('throttle:10,1')
    ->name('mini-course.quick.magic');

// Страница одного курса (короткий path /k/{slug}; legacy /online/kursy/* → 301 ниже)
Route::get('/k/{course:slug}', [ShopController::class, 'show'])
    ->middleware('course.canonical')
    ->name('shop.course.show');

// H2762 R12 — next-step click logger (Kochergina card only when flag is on).
Route::get('/online/next-step/{target}', [StorefrontAnalyticsController::class, 'nextStep'])
    ->name('shop.next-step');

// Публичный «Пример урока»: отдаёт ТОЛЬКО preview-урок этого курса (is_preview),
// без auth. Никакого lesson-id в URL — гость не может запросить произвольный урок.
Route::get('/k/{course:slug}/preview', [ShopController::class, 'preview'])
    ->middleware('course.canonical')
    ->name('shop.course.preview');

// === ВСТРАИВАЕМЫЙ ВИДЖЕТ РАСПИСАНИЯ (H1427, wave 1b) ===
// Голый HTML-документ без layout/auth; клиентский JS тянет /api/public/schedule.
// frame-ancestors выставляется прямо на ответе (см. PublicWidgetController) — только этот роут.
Route::get('/widgets/schedule', [PublicWidgetController::class, 'schedule'])->name('widgets.schedule');

// === ПУБЛИЧНАЯ СТРАНИЦА «РАСПИСАНИЕ» (H4340) ===
// Все расписания всех курсов тем же билдером, что и Telegram-пост (H4328).
// Виджет выше остаётся встраиваемой поверхностью samskrtam.ru/raspisanie;
// эта страница — человеческий эквивалент на samskrte.ru. Без auth.
Route::get('/raspisanie', PublicSchedulePageController::class)
    ->name('schedule.page');

// H5233: живые группы семейства Кочергиной с канвой и кликом на заявку.
// Объявлен рядом с /raspisanie; точный путь, паттерн /raspisanie его не съедает.
Route::get('/raspisanie/kochergina', [PublicSchedulePageController::class, 'groups'])
    ->name('schedule.groups');

// Редиректы со старых URL витрины (SEO + старые ссылки/закладки/реклама).
// Имена роутов сохранены, меняются только пути — поэтому route() ниже валиден.
// Специфичный /shop/course/* — ДО общего /shop, иначе общий перехватит.
Route::get('/shop/course/{slug}', function (string $slug) {
    $course = Course::resolveBySlug($slug);
    abort_if($course === null, 404);

    return redirect()->route('shop.course.show', $course->slug, 301);
});
Route::get('/online/kursy/{slug}', function (string $slug) {
    $course = Course::resolveBySlug($slug);
    abort_if($course === null, 404);

    return redirect()->route('shop.course.show', $course->slug, 301);
});
Route::get('/online/kursy/{slug}/preview', function (string $slug) {
    $course = Course::resolveBySlug($slug);
    abort_if($course === null, 404);

    return redirect()->route('shop.course.preview', $course->slug, 301);
});
Route::get('/shop', fn () => redirect()->route('shop.index', [], 301));

// Auth-state probe for the free static games under public/lila/ — lets
// gate.js skip the "register" wall for logged-in students. Public, web-guard
// (session cookie) so it reflects the browser's own login; no CSRF (GET, no
// state change). See public/lila/gate.js.
Route::get('/api/games/auth', fn () => response()->json(['authenticated' => auth()->check()]))
    ->name('games.auth');

// H4396 — серверная половина ворот /lila: бюджет бесплатных раундов живёт в
// game_events (event=round), ключ — производный от web-сессии (не от
// localStorage). GET читает бюджет, POST фиксирует один завершённый раунд;
// оба публичные (как games/auth — web-guard, состояние браузерной сессии),
// POST без CSRF (как games/event — маячок без токена), затроттлён.
Route::get('/api/games/budget', [LilaGateController::class, 'budget'])
    ->middleware('throttle:60,1')
    ->name('games.budget');
Route::post('/api/games/round', [LilaGateController::class, 'round'])
    ->middleware('throttle:60,1')
    ->name('games.round');

// First-party funnel telemetry for the same free games (H1360). Public + web-guard
// so the `authenticated` flag is read server-side from the browser session (the
// client cannot spoof it); anonymous, no PII stored. CSRF-exempt (see
// VerifyCsrfToken) because the beacon carries no token; throttled per IP.
Route::post('/api/games/event', [GameTelemetryController::class, 'store'])
    ->middleware('throttle:60,1')
    ->name('games.event');

// H1680 — Wave 2: onboarding-from-games SRS import. Auth-only (it only ever
// reads the CALLER's own game_events, matched by the anon_id they post back);
// throttled like the other games endpoints. No-op while srs.enabled is OFF.
Route::post('/api/games/srs-onboarding-import', [GamesSrsOnboardingController::class, 'store'])
    ->middleware(['auth', 'throttle:10,1'])
    ->name('games.srs-onboarding-import');

// Public deck trial (shareable per-deck URLs, no auth). Canonical path: /koloda.
// Must sit BEFORE the promo catch-all /{slug}. Same srs.enabled gate as cabinet.
if (config('srs.enabled')) {
    Route::get('/koloda', [SrsController::class, 'publicIndex'])->name('srs.index');

    // Язык словом в пути вместо ?lang= (H3093-паттерн). ДО /koloda/{slug} —
    // иначе implicit slug съел бы /koloda/yazyk как имя колоды.
    Route::get('/koloda/yazyk/{word}', [SrsController::class, 'publicIndex'])
        ->where('word', 'sanskrit|hindi|vse')
        ->name('srs.index.lang');

    Route::get('/koloda/{slug}', [SrsController::class, 'publicReview'])->name('srs.deck');

    // Legacy /srs → /koloda (301). Keep old Telegram/blog links working.
    Route::permanentRedirect('/srs', '/koloda');
    Route::get('/srs/{slug}', function (string $slug) {
        return redirect('/koloda/'.$slug, 301);
    })->where('slug', '[A-Za-z0-9\-]+');
}
