<?php

use App\Filament\Resources\UserResource;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CertificateRegistryController;
use App\Http\Controllers\CertificateVerificationController;
use App\Http\Controllers\ContentCalendarShareController;
use App\Http\Controllers\Editor\LectureDraftController;
use App\Http\Controllers\GiftCertificateController;
use App\Http\Controllers\JoinClassController;
use App\Http\Controllers\LlmsTxtController;
use App\Http\Controllers\MilestoneCertificatePreviewController;
use App\Http\Controllers\PartnerController;
use App\Http\Controllers\PublicChatController;
use App\Http\Controllers\PublicPresenceController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SubscriberMagnetFileController;
use App\Http\Controllers\SurveyPageController;
use App\Http\Middleware\RequireTwoFactor;
use App\Models\User;
use Illuminate\Support\Facades\Route;

// --- РЕДАКТОР ЛЕКЦИЙ (Filament-панель /editor) ---
Route::middleware(['web', 'auth'])
    ->prefix('editor/lectures/{draft}')
    ->name('editor.lecture.')
    ->group(function () {
        Route::get('preview', [LectureDraftController::class, 'preview'])
            ->name('preview');
        Route::get('asset/{path}', [LectureDraftController::class, 'asset'])
            ->where('path', '.*')
            ->name('asset');
        // H7830: r7 intent — поверхности изменения данных остаются под гейтом,
        // даже когда маршрут зарегистрирован вне стека панели. GET-чтения
        // (preview/asset) остаются открытыми по р7 (рулинг MG 07-11-2026).
        Route::post('patch', [LectureDraftController::class, 'patch'])
            ->middleware(RequireTwoFactor::class)
            ->name('patch');
    });

// --- SITEMAP ДЛЯ ПОИСКОВЫХ РОБОТОВ ---
// ВАЖНО: до catch-all /{slug}
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');

// Generated /llms.txt (SAMSKRTE-SEO-H2 W3). Not a static dump.
Route::get('/llms.txt', [LlmsTxtController::class, 'index'])->name('llms.txt');

// --- ВЕРИФИКАЦИЯ СЕРТИФИКАТА (ссылка из QR-кода) ---
// ВАЖНО: до catch-all /{slug}, публичный без auth.
Route::get('/verify/{number}', [CertificateVerificationController::class, 'show'])
    ->name('certificate.verify');

// --- ЖИВОЙ ПРЕДПРОСМОТР ДОКУМЕНТА ВЕХИ (iframe в форме вех в курсе) ---
// Рендерит certificates.default — тот же блейд, что dompdf печатает в PDF.
// auth + гейт ADMIN/TEACHER внутри контроллера.
Route::get('/certificates/milestone-preview', [MilestoneCertificatePreviewController::class, 'show'])
    ->middleware('auth')
    ->name('certificates.milestone-preview');

// --- ПУБЛИЧНЫЙ РЕЕСТР ВЫДАННЫХ СЕРТИФИКАТОВ/СПРАВОК ---
// ВАЖНО: до catch-all /{slug}, публичный без auth. Полные ФИО — решение MG.
Route::get('/sertifikat', [CertificateRegistryController::class, 'index'])
    ->name('certificate.registry');

// Старый адрес /sertifikaty остаётся живым 301-редиректом: он уже попал в sitemap.
Route::get('/sertifikaty', function () {
    $query = request()->getQueryString();

    return redirect('/sertifikat'.($query ? '?'.$query : ''), 301);
});

// --- ПОДАРОЧНЫЕ СЕРТИФИКАТЫ (H3334) ---
// ВАЖНО: до catch-all /{slug}. Каждая поверхность самогейтится флагом
// features.gift_certificates (404 при OFF — см. GiftCertificateController).
// Активация — только для залогиненных (доступ открывается конкретному юзеру);
// POST троттлится против перебора кодов; верификация публична, как /verify/{number}.
Route::get('/gift/activate', [GiftCertificateController::class, 'showActivate'])
    ->name('gift.activate');
Route::post('/gift/activate', [GiftCertificateController::class, 'activate'])
    ->middleware('throttle:10,1')
    ->name('gift.activate.attempt');
Route::get('/gift/verify/{number}', [GiftCertificateController::class, 'verify'])
    ->name('gift.verify');

// --- ПУБЛИЧНЫЕ АНКЕТЫ (движок опросов; рулинг MG 24-08-2026 — вариант Б) ---
// ВАЖНО: до catch-all /{slug}. Самогейтится флагом SURVEYS_ENABLED (404 при OFF).
// POST троттлится против спама + ханипот в форме (SurveyPageController@store).
Route::get('/anketa/{slug}', [SurveyPageController::class, 'show'])
    ->name('survey.show');
Route::post('/anketa/{slug}', [SurveyPageController::class, 'store'])
    ->middleware('throttle:20,60')
    ->name('survey.store');

// Телеметрия воронки (H5098): started/page с фронта. Без ПДн, только счётчики.
// ВАЖНО: длиннее /anketa/{slug} — конфликтов маршрутов нет.
Route::post('/anketa/{slug}/event', [SurveyPageController::class, 'event'])
    ->middleware('throttle:60,1')
    ->name('survey.event');

// Выгрузка ответов CSV для куратора (админ/менеджер).
Route::get('/admin/surveys/{slug}/export', [SurveyPageController::class, 'exportCsv'])
    ->middleware('throttle:30,60')
    ->name('survey.export');

// Агрегат воронки для куратора (H5098; админ/менеджер, только количества).
Route::get('/admin/surveys/{slug}', [SurveyPageController::class, 'funnel'])
    ->name('survey.funnel');
Route::get('/gift/{certificate}/download', [GiftCertificateController::class, 'download'])
    ->middleware(['auth', 'throttle:10,1'])
    ->name('gift.download');

// Файл магнита подписчика: подписанная ссылка из письма, кабинета и бота.
// Прямой /storage больше не отдаёт файл. Неактивный магнит закрыт даже по старой подписи.
Route::get('/subscriber-magnets/{magnet}/file', [SubscriberMagnetFileController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1'])
    ->whereNumber('magnet')
    ->name('subscriber-magnet.file');

// --- КОРОТКАЯ ССЫЛКА НА КАРТОЧКУ СТУДЕНТА (для заметок в Telegram-контактах) ---
// ВАЖНО: до catch-all /{slug}. Префикс /u (а не /s — тот занят блогом, prefix('s')).
// Ведёт на режим ПРОСМОТРА карточки; доступ под guard'ом Filament-панели admin.
Route::get('/u/{user}', function (User $user) {
    return redirect(UserResource::getUrl('view', ['record' => $user]));
})->whereNumber('user')->name('student.shortlink');

// --- ПЕРСОНАЛЬНЫЙ iCAL/WEBCAL-ФИД РАСПИСАНИЯ (Google Calendar Phase 1) ---
// ВАЖНО: до catch-all /{slug}. Публичный: доступ по токену в URL, не по сессии
// (Google сам опрашивает ссылку) — см. docs/GOOGLE_CALENDAR_INTEGRATION_ROADMAP.md.
Route::get('/calendar/feed/{user}/{token}.ics', [CalendarFeedController::class, 'show'])
    ->whereNumber('user')->name('student.calendar.feed');

// --- H6347: ВЫДАЧА FEED-ТОКЕНА ПРЕПОДАВАТЕЛЮ/АДМИНУ (будильник T−10) ---
// До сих пор токен выдавался только в студкабинете (student.calendar); здесь —
// та же фид-ссылка, но страница доступна teacher/admin-юзеру. ВАЖНО: до
// catch-all /{slug}. regenerate() переиспользован — он делает back() без
// привязки к имени маршрута.
Route::middleware('auth')->group(function () {
    Route::get('/teacher-calendar', [CalendarFeedController::class, 'teacherPage'])
        ->name('teacher.calendar');
    Route::post('/teacher-calendar/feed/regenerate', [CalendarFeedController::class, 'regenerate'])
        ->name('teacher.calendar.feed.regenerate');
});

// --- ТРЕКИНГ-РЕДИРЕКТ «ПОДКЛЮЧИТЬСЯ К ЗАНЯТИЮ» (учёт посещаемости) ---
// ВАЖНО: до catch-all /{slug}. Публичный: кабинетная ссылка ловит юзера из сессии,
// бот/напоминания приходят подписанным URL с user id (внутри JoinClassController).
Route::get('/class/{schedule}/join', [JoinClassController::class, 'join'])
    ->whereNumber('schedule')->name('class.join');

// --- СОЦИАЛЬНАЯ АВТОРИЗАЦИЯ (Socialite) ---
// ВАЖНО: до catch-all /{slug}. Провайдер включается заданием client_id в .env,
// иначе redirect/callback отдают 404 (см. SocialAuthService::isEnabled).
Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirect'])
    ->name('social.redirect');
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'callback'])
    ->name('social.callback');

// --- ЛЕНДИНГИ (БЕЗ ПРЕФИКСА) ---
// ВАЖНО: Этот маршрут ВСЕГДА строго в самом низу!
// === ПАРТНЁРСКАЯ (АГЕНТСКАЯ) ПРОГРАММА (за флагом config/partner.php) ===
// Публичный лендинг с условиями + приём заявок. Контроллер сам отдаёт 404,
// когда программа выключена. throttle на регистрацию — публичный приём формы.
Route::get('/partners', [PartnerController::class, 'landing'])->name('partners.landing');
// Чистая (SEO-friendly, без «?») партнёрская ссылка: /mitram/<КОД> → сессия + редирект на /.
Route::get('/mitram/{code}', [PartnerController::class, 'track'])->name('partners.track');
Route::post('/partners/register', [PartnerController::class, 'register'])
    ->middleware('throttle:10,1')
    ->name('partners.register');
Route::get('/partners/{code}', [PartnerController::class, 'registered'])->name('partners.registered');

// === ЖИВОЙ ВЕБ-ЧАТ ПОДДЕРЖКИ (H536) ===
// Публичный, rate-limited: гость/студент открывает тред и шлёт сообщение без
// перезагрузки; бродкаст оператору через Reverb (Phase 3). Строго до catch-all.
Route::post('/chat/message', [PublicChatController::class, 'store'])
    ->middleware('throttle:30,1')
    ->name('chat.message');
Route::get('/chat/history', [PublicChatController::class, 'history'])
    ->middleware('throttle:60,1')
    ->name('chat.history');

// Presence-beacon проактивного монитора посетителей (H1197, Jivo-паритет Pillar 2).
// Публичный, rate-limited; за флагом support_visitor_presence (иначе no-op). Виджет
// стучит сюда с интервалом support_presence.beacon_interval_seconds. Строго до catch-all.
Route::post('/support/presence', [PublicPresenceController::class, 'ping'])
    ->middleware('throttle:20,1')
    ->name('support.presence');

// Iframe-эмбед веб-чата для samskrtam.ru (H5451). Страница без лейаута кабинета:
// только support-chat-widget; ?page= (товар магазина) уходит в приветствие и
// телеметрию entry_url. Самогейтится флагом support_chat_embed (OFF → 404);
// троттлинг как у chat/message; CSP frame-ancestors — только на этом ответе.
// Строго до catch-all.
Route::get('/chat/embed', [PublicChatController::class, 'embed'])
    ->middleware('throttle:30,1')
    ->name('chat.embed');

// Карточка слота календаря контента для превью ссылки в VK (og:image —
// картинка вложения): так картинка доходит до стены без права photos у
// токена. Подпись в пути; без картинки — 404. Строго до catch-all.
Route::get('/cc/{slot}/{sig}', [ContentCalendarShareController::class, 'show'])
    ->whereNumber('slot')
    ->middleware('throttle:60,1')
    ->name('content-calendar.share');
