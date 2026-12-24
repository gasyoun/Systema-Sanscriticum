<?php

use App\Http\Controllers\Api\AnonsApiController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CabinetController;
use App\Http\Controllers\Api\LessonBannerController;
use App\Http\Controllers\Api\LessonController;
use App\Http\Controllers\Api\PartnerBotController;
use App\Http\Controllers\Api\PublicScheduleController;
use App\Http\Controllers\Api\PublicTrialBookController;
use App\Http\Controllers\Api\PublicWaitlistController;
use App\Http\Controllers\Api\VkBotController;
use App\Http\Controllers\Api\VkTokenController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\Webhooks\ExamScoresWebhookController;
use App\Http\Controllers\Webhooks\InboundEmailWebhookController;
use App\Http\Controllers\Webhooks\LeadStepWebhookController;
use App\Http\Controllers\Webhooks\LectureClipCallbackWebhookController;
use App\Http\Controllers\Webhooks\MaxMagnetWebhookController;
use App\Http\Controllers\Webhooks\PaypalSubscriptionsWebhookController;
use App\Http\Controllers\Webhooks\TelegramBusinessWebhookController;
use App\Http\Controllers\Webhooks\TelegramMagnetWebhookController;
use App\Http\Controllers\Webhooks\TelegramZapisiWebhookController;
use App\Http\Controllers\Webhooks\VkMagnetCallbackController;
use App\Http\Controllers\Webhooks\ZoomWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    $user = $request->user();

    return response()->json([
        'id' => $user->id,
        'name' => $user->name,
        'email' => $user->email,
        'prana_balance' => (int) $user->prana_balance,
    ]);
});

// === ПУБЛИЧНЫЙ ФИД РАСПИСАНИЯ (H1427, wave 1b) ===
// Без аутентификации, для встраиваемого виджета samskrtam.ru/raspisanie.
// Строгий allowlist полей в PublicScheduleResource; троттлинг 30/мин; кэш 5 мин.
Route::get('/public/schedule', [PublicScheduleController::class, 'index'])
    ->middleware('throttle:30,1')
    ->name('api.public.schedule');

// H3248: публичная запись на бесплатное пробное занятие из виджета. Требует ОБА
// флага (crm_trial_widget_public + crm_trial_booking), иначе контроллер 404.
// В ответе никогда нет ссылки Zoom или внутренних id. Троттлинг 5/мин.
Route::post('/public/schedule/book', PublicTrialBookController::class)
    ->middleware('throttle:5,1')
    ->name('api.public.schedule.book');

// === ПУБЛИЧНЫЙ СПИСОК ОЖИДАНИЯ (MG 31-08-2026, волна 1) ===
// Read-only фид кандидатов (голоса/цена/минимум/не-раньше). Голосование —
// отдельный auth:sanctum эндпоинт, флаг waitlist_voting ON, иначе 404.
// Allowlist в PublicWaitlistResource: только слаги, без id/PII/прогнозов.
Route::get('/public/waitlist', [PublicWaitlistController::class, 'index'])
    ->middleware('throttle:30,1')
    ->name('api.public.waitlist');

Route::post('/public/waitlist/vote', [PublicWaitlistController::class, 'vote'])
    ->middleware('throttle:10,1')
    ->name('api.public.waitlist.vote');

// === МОБИЛЬНОЕ ПРИЛОЖЕНИЕ (Sanctum personal access tokens) ===
Route::prefix('v1')->group(function () {
    // Публичный логин (выдаёт токен). Троттлим — публичный приём пароля.
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('api.auth.login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('api.auth.me');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
        // H4663: отзыв всех мобильных токенов (п.8 аудита периметра 14-09).
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])->name('api.auth.logoutAll');

        Route::get('/courses', [CabinetController::class, 'courses'])->name('api.courses');
        Route::get('/courses/{slug}/lessons', [CabinetController::class, 'lessons'])->name('api.courses.lessons');
    });
});

// Секретные n8n-эндпоинты (X-Secret-Key, fail-closed в LessonController::guard).
// H4663 (аудит периметра 14-09, п.4): раньше были единственными публичными
// POST-ручками без throttle — перебор общего секрета шел на скорости сети,
// а вебхуки Точки/Zoom/PayPal жгли CPU на проверке подписи без ограничений.
Route::post('/sync-lessons', [LessonController::class, 'sync'])
    ->middleware('throttle:30,1');
Route::post('/lessons/from-zoom', [LessonController::class, 'storeFromZoom'])
    ->middleware('throttle:30,1');
Route::post('/lessons/from-zoom-hold', [LessonController::class, 'storeZoomHold'])
    ->middleware('throttle:30,1');
Route::get('/lessons/teacher-chat', [LessonController::class, 'teacherChat'])
    ->middleware('throttle:30,1');
// Расшифровка Deepgram из того же сценария: без неё нарезка клипов пуста.
Route::post('/lessons/{lesson}/transcript', [LessonController::class, 'storeTranscript'])
    ->middleware('throttle:30,1')
    ->name('api.lessons.transcript');

Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle'])
    ->middleware('verify.tg.bot');

Route::post('/vk-webhook', [VkBotController::class, 'handle'])
    ->middleware('verify.vk.bot');

Route::post('/webhooks/tochka', [WebhookController::class, 'handleTochkaWebhook'])
    ->middleware('throttle:60,1');

// H2027 PayPal Subscriptions — dark flag (404 when PAYPAL_SUBSCRIPTIONS_ENABLED=false).
Route::post('/webhooks/paypal-subscriptions', PaypalSubscriptionsWebhookController::class)
    ->middleware('throttle:60,1')
    ->name('webhook.paypal.subscriptions');

// Zoom Event Subscription: запись вебинара готова (recording.completed) +
// проверка URL. Подпись (x-zm-signature) проверяется внутри контроллера.
Route::post('/webhooks/zoom', [ZoomWebhookController::class, 'handle'])
    ->middleware('throttle:60,1')
    ->name('webhook.zoom');

// === LEAD MAGNET WEBHOOKS ===
// Отдельные эндпоинты от существующих /telegram/webhook и /vk-webhook (те — для user-уведомлений).
Route::post('/webhooks/telegram-magnet', [TelegramMagnetWebhookController::class, 'handle'])
    ->middleware('verify.tg.magnet')
    ->name('webhook.magnet.telegram');

// Per-bot: свой бот на каждый лендинг. {webhookKey} резолвит LandingBot,
// secret сверяется в middleware. Апдейты форвардятся в n8n (анкета/прогрев).
Route::post('/webhooks/telegram-magnet/{webhookKey}', [TelegramMagnetWebhookController::class, 'handlePerBot'])
    ->middleware('verify.tg.magnet')
    ->name('webhook.magnet.telegram.bot');

Route::post('/webhooks/vk-magnet', [VkMagnetCallbackController::class, 'handle'])
    ->middleware('verify.vk.magnet')
    ->name('webhook.magnet.vk');

Route::post('/webhooks/max-magnet/{secret}', [MaxMagnetWebhookController::class, 'handle'])
    ->middleware('verify.max.magnet')
    ->name('webhook.magnet.max');

// «Лид дошёл до шага бота» — n8n зовёт при достижении именованного шага сценария.
// Секрет в заголовке X-Webhook-Secret (services.n8n.lead_step_secret).
Route::post('/webhooks/lead-step', [LeadStepWebhookController::class, 'handle'])
    ->middleware('verify.n8n.leadstep')
    ->name('webhook.lead-step');

// Баллы экзамена «Санка» из Google-таблицы преподавателя — n8n читает лист по
// расписанию и шлёт батч сюда. Секрет в X-Webhook-Secret
// (services.n8n.exam_scores_secret). Санка-вехи автовыдаются только студентам
// с баллами (MilestoneCertificateIssuer).
Route::post('/webhooks/exam-scores', [ExamScoresWebhookController::class, 'handle'])
    ->middleware('verify.n8n.examscores')
    ->name('webhook.exam-scores');

// «Клипы нарезаны» (H1452, Wave 4) — n8n зовёт после ffmpeg-нарезки + VK-аплоада.
// Секрет в X-Webhook-Secret (services.n8n.clip_callback_secret); маршрут сам
// отвечает 404 при выключенном features.clip_marketing (см. контроллер).
Route::post('/webhooks/lecture-clip-callback', [LectureClipCallbackWebhookController::class, 'handle'])
    ->middleware('verify.n8n.clipcallback')
    ->name('webhook.lecture-clip-callback');

// Плашки занятий — n8n «Плашки занятий» забирает готовые JPEG и отчитывается о
// доставке в папки групп на Google Диске. Секрет в X-Webhook-Secret
// (services.n8n.lesson_banners_secret); 404 при выключенном features.lesson_banners.
Route::middleware(['verify.n8n.lessonbanners', 'throttle:60,1'])->group(function () {
    Route::get('/lesson-banners/due', [LessonBannerController::class, 'due'])
        ->name('api.lesson-banners.due');
    Route::post('/lesson-banners/{banner}/delivered', [LessonBannerController::class, 'delivered'])
        ->whereNumber('banner')
        ->name('api.lesson-banners.delivered');
});

// Рилсы-автопостинг — n8n берёт действующий VK-токен у прода прямо перед
// загрузкой видео (токен живёт час, refresh — только здесь, VkTokenManager).
Route::middleware(['verify.n8n.vktoken', 'throttle:30,1'])
    ->get('/n8n/vk-token', [VkTokenController::class, 'show'])
    ->name('api.n8n.vk-token');

// === TELEGRAM TRACK C: @zapisi_ORSbot (H164, D8) ===
// Отдельный от /telegram/webhook (user-уведомления) и /webhooks/telegram-magnet
// (lead-magnet) эндпоинт для class-booking бота. Секрет из MarketingSetting.
Route::post('/webhooks/telegram-zapisi', [TelegramZapisiWebhookController::class, 'handle'])
    ->middleware('verify.tg.zapisi')
    ->name('webhook.zapisi.telegram');

// === TELEGRAM BUSINESS (H5065): бот управляет чатом и отвечает ОТ ИМЕНИ аккаунта ===
// Флаг features.telegram_business_bot OFF → 404 (middleware, fail-closed), пустой
// секрет → 403. Принимаем бизнес-апдейты (business_connection / business_message),
// кладём в support-инбокс и прогоняем ту же полосу автоответа, что у лички.
Route::post('/webhooks/telegram-business', [TelegramBusinessWebhookController::class, 'handle'])
    ->middleware('verify.tg.business')
    ->name('webhook.telegram-business');

// === ВХОДЯЩИЙ EMAIL (H3462): zabota@samskrte.ru → проводник (n8n на .91) → сюда ===
// Письмо раскладывается в chat_messages (source='email') через InboundEmailIngester:
// дедуп по Message-ID, нераспознанный отправитель — в видимую очередь, не в никуда.
// Секрет пути проверяет verify.inbound.email (fail-closed 403); флаг
// support_inbound_email OFF → контроллер 404. Троттлинг против перебора секрета.
Route::post('/webhooks/inbound-email/{secret}', [InboundEmailWebhookController::class, 'handle'])
    ->middleware(['verify.inbound.email', 'throttle:30,1'])
    ->name('webhook.inbound-email');

// === ПАРТНЁРСКИЙ БОТ (агентская программа) ===
// Внешний Telegram-бот (@Partner_..._bot, ?start=agent) регистрирует партнёров
// и запрашивает их статистику. Общий секрет — заголовок X-Partner-Bot-Secret
// (config partner.bot_secret; обязателен, когда программа включена). throttle против перебора.
Route::prefix('partner-bot')->middleware(['verify.partner.bot', 'throttle:30,1'])->group(function () {
    Route::post('/register', [PartnerBotController::class, 'register'])->name('api.partner-bot.register');
    Route::post('/stats', [PartnerBotController::class, 'stats'])->name('api.partner-bot.stats');
});

// === ANONS PUBLISHING API (H5049 R10) ===
// Аутентифицированный интерфейс подсистемы публикаций: draft/preview/
// publish/schedule/status/metrics/rollback. CLI anons:* зовёт тот же
// AnonsPublishingService. Токены — Sanctum personal access tokens.
Route::prefix('anons')->middleware(['auth:sanctum', 'throttle:30,1'])->group(function () {
    Route::post('/', [AnonsApiController::class, 'draft'])->name('api.anons.draft');
    Route::post('/preview', [AnonsApiController::class, 'preview'])->name('api.anons.preview');
    Route::post('/publish', [AnonsApiController::class, 'publish'])->name('api.anons.publish');
    Route::get('/{key}', [AnonsApiController::class, 'status'])->name('api.anons.status');
    Route::post('/{key}/metrics', [AnonsApiController::class, 'metrics'])->name('api.anons.metrics');
    Route::post('/{key}/rollback', [AnonsApiController::class, 'rollback'])->name('api.anons.rollback');
});
