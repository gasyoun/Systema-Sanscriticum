<?php

namespace App\Providers;

use App\Http\Middleware\RequireTwoFactor;
use App\Livewire\AuthorizedCuratorCuration;
use App\Livewire\AuthorizedCuratorPanel;
use App\Livewire\Hooks\AuthorizeFilamentRelationManager;
use App\Livewire\Hooks\AuthorizeFilamentWidget;
use App\Models\Article;
use App\Models\ArticleView;
use App\Models\ContentCandidate;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\IpExpense;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LectureClip;
use App\Models\Lesson;
use App\Models\MessageTemplate;
use App\Models\Payment;
use App\Models\Schedule;
use App\Observers\ArticleViewObserver;
use App\Observers\ContentCandidateObserver;
use App\Observers\CourseBlockObserver;
use App\Observers\CourseCoverWebpObserver;
use App\Observers\IpExpenseAuditObserver;
use App\Observers\LandingPageObserver;
use App\Observers\LeadAuditObserver;
use App\Observers\LectureClipObserver;
use App\Observers\LessonObserver;
use App\Observers\MessageTemplateAuditObserver;
use App\Observers\PaymentAuditObserver;
use App\Observers\PaymentDealBridgeObserver;
use App\Observers\PaymentObserver;
use App\Observers\PaymentTelemetryObserver;
use App\Observers\ScheduleObserver;
use App\Observers\SitemapCacheInvalidator;
use App\Services\Lecture\LectureAiClient;
use App\Services\Lecture\LectureBuilderClient;
use App\Services\Payments\HttpPaypalWebhookSignatureVerifier;
use App\Services\Payments\PaypalWebhookSignatureVerifier;
use App\Services\Payroll\PayrollRateCalculator;
use App\Services\Support\Faq\EmbeddingProvider;
use App\Services\Support\Faq\NullEmbeddingProvider;
use App\Services\Support\Faq\OllamaEmbeddingProvider;
use App\Services\Telegram\DaemonProcessProbe;
use App\Services\Telegram\ProcDaemonProcessProbe;
use App\Services\Webinar\WebinarProvider;
use App\Services\Zoom\ZoomService;
use App\Support\Backup\BackupListCommand;
use App\Support\Backup\BackupRunCommand;
use App\Support\Deploy\DeployDriftInspector;
use App\Support\Mail\SenderNameSetting;
use App\Support\NextIntroSession;
use App\Support\ServerGuards\ShellSystemInspector;
use App\Support\ServerGuards\SystemInspector;
use Closure;
use Filament\Support\View\Components\Modal;
use Illuminate\Filesystem\FilesystemAdapter as LaravelFilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use League\Flysystem\WebDAV\WebDAVAdapter;
use Livewire\Livewire;
use Livewire\LivewireManager;
use Sabre\DAV\Client;
use Spatie\Backup\Commands\BackupCommand;
use Spatie\Backup\Commands\ListCommand;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // H3532: калькулятор формул «на руки» читает сгенерированный
        // config/teacher_rates.php на момент резолва (тесты подменяют config).
        $this->app->bind(
            PayrollRateCalculator::class,
            fn () => new PayrollRateCalculator((array) config('teacher_rates')),
        );
        $this->app->singleton(
            LectureBuilderClient::class,
            fn () => LectureBuilderClient::fromConfig(),
        );
        $this->app->singleton(
            LectureAiClient::class,
            fn () => LectureAiClient::fromConfig(),
        );
        // bind (не singleton): креды читаются из config на момент резолва —
        // важно для тестов, где config('services.zoom.*') ставится в setUp.
        $this->app->bind(
            ZoomService::class,
            fn () => ZoomService::fromConfig(),
        );
        // Шов GC-B3: до руления о смене провайдера дефолтный драйвер — Zoom.
        $this->app->bind(
            WebinarProvider::class,
            fn () => ZoomService::fromConfig(),
        );

        // H1914/H1931: SystemInspector — шов для cabinet:probe / guards:verify.
        // bind (не singleton): тесты подставляют FakeSystemInspector через
        // $this->app->instance(...) и доказывают, что critical-находка доходит
        // до вердикта пробы (раньше был hard-coded `new ShellSystemInspector`).
        $this->app->bind(
            PaypalWebhookSignatureVerifier::class,
            HttpPaypalWebhookSignatureVerifier::class,
        );
        $this->app->bind(SystemInspector::class, ShellSystemInspector::class);

        // H3803: путь к чекауту — base_path(), но через контейнер, чтобы тест
        // подменял инспектора подклассом и не зависел от того, есть ли под
        // рукой git-remote.
        $this->app->singleton(
            DeployDriftInspector::class,
            fn () => new DeployDriftInspector(base_path()),
        );

        // Livewire snapshots component hooks when it boots, so the widget gate
        // must be registered during provider registration. afterResolving does
        // not replay for an already resolved singleton.
        $registerWidgetHook = function (): void {
            Livewire::componentHook(AuthorizeFilamentWidget::class);
        };
        // Livewire snapshots component hooks when it boots, so the relation
        // manager gate must be registered during provider registration.
        // afterResolving does not replay for an already resolved singleton.
        $registerRelationManagerHook = function (): void {
            Livewire::componentHook(AuthorizeFilamentRelationManager::class);
        };
        if ($this->app->resolved(LivewireManager::class)) {
            $registerWidgetHook();
            $registerRelationManagerHook();
        } else {
            $this->app->afterResolving(LivewireManager::class, $registerWidgetHook);
            $this->app->afterResolving(LivewireManager::class, $registerRelationManagerHook);
        }

        // 24-11-2026: имя отправителя писем — .env, кеш конфига и очередь в одном
        // объекте, потому что правка .env без config:cache и queue:restart не
        // действует (см. SenderNameSetting). singleton с путями через base_path(),
        // как у DeployDriftInspector: тест подменяет инстанс на временных файлах.
        $this->app->singleton(
            SenderNameSetting::class,
            fn () => new SenderNameSetting(base_path('.env'), app()->getCachedConfigPath()),
        );

        // H3121: тот же шов для надзора за демоном MadelineProto. bind, а не
        // singleton, по той же причине — тест подменяет пробу на фейковую и
        // доказывает, что демон в ЧУЖОЙ cgroup будет погашен, не имея под
        // рукой ни /proc, ни systemd.
        $this->app->bind(DaemonProcessProbe::class, ProcDaemonProcessProbe::class);

        // H3195 / FINDINGS §513: Spatie Zip::addFile defaults to LENGTH_TO_END,
        // so a live storage/app member that shrinks between add and close()
        // fails backup:run with ER_DATA_LENGTH. Bind our command so the zip
        // path snapshots each member next to the archive before addFile.
        $this->app->bind(BackupCommand::class, BackupRunCommand::class);

        // H6916: spatie backup:list меряет каждый файл отдельным WebDAV-запросом
        // (414 частей off-site = сотни PROPFIND, >3 минут на прогон), поэтому
        // живая проба списка архивов непригодна. Bind нашего ListCommand, который
        // считает строку диска из ОДНОГО Depth-1 листинга каталога off-site —
        // `php artisan backup:list` остаётся точкой входа, vendor/ не тронут.
        $this->app->bind(ListCommand::class, BackupListCommand::class);

        // H4001 (Wave 3 leverage-плана): dense-нога FAQ-ретривала. bind, а не
        // singleton: driver читается из config на момент резолва — тесты и
        // config:cache на проде подменяют ногу без пересборки контейнера.
        // null/неизвестный драйвер → NullEmbeddingProvider (BM25-пол).
        $this->app->bind(EmbeddingProvider::class, function () {
            return match ((string) config('knowledge.driver')) {
                'ollama' => new OllamaEmbeddingProvider,
                default => new NullEmbeddingProvider,
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // --- 1. ИСПРАВЛЕНИЕ КРИТ 3: Умное включение HTTPS ---
        // Включаем https только если сайт на продакшене (APP_ENV=production)
        // или если мы явно попросили об этом через конфиг.
        if (app()->isProduction() || config('app.force_https', false)) {
            URL::forceScheme('https');
        }

        if (str_contains(config('app.url'), 'trycloudflare.com')) {
            URL::forceScheme('https');
        }
        // ----------------------------------------------------

        // H4663 (аудит периметра 14-09, п.7): CSP-Report-Only живёт отдельным
        // middleware AddCspReportOnly в web-группе (Kernel.php) — closure в
        // middleware-группе не резолвится MiddlewareNameResolver'ом.

        // H7830 (r7 residual, 08-11-2026): Livewire-обновления компонентов идут
        // через вендорный POST /livewire/update, который несёт только группу
        // `web` — гейты из стеков панелей там не выполняются. Регистрация
        // RequireTwoFactor как persistent-middleware заставляет Livewire
        // повторно прогонять его для тех компонентов, чей ИСХОДНЫЙ маршрут
        // рендера его нёс (страницы панелей /admin и /editor). Публичные и
        // кабинетные компоненты (Shop, StudentChat, StudentPayments, SrsReview,
        // …) рендерятся через маршруты без гейта — их обновления не
        // затрагиваются: р7 (MG 07-11) держит кабинет для админ-роли открытым.
        Livewire::addPersistentMiddleware(RequireTwoFactor::class);

        // Пакет регистрирует curator-panel и curator-curation в своём boot.
        // Подмена после всех провайдеров закрывает поиск, getFiles и кроп
        // той же политикой, что список.
        $this->app->booted(function (): void {
            Livewire::component('curator-panel', AuthorizedCuratorPanel::class);
            Livewire::component('curator-curation', AuthorizedCuratorCuration::class);
        });

        // 2. Наблюдатель
        Schedule::observe(ScheduleObserver::class);

        // 3. Локаль
        Carbon::setLocale('ru');

        // Модалки админки не закрываются кликом по затемнению. Закрытие вызывает
        // unmountAction() → array_pop(mountedActionsData), то есть введённые данные
        // стираются НА СЕРВЕРЕ: перехватить и вернуть их нечем. Случай из жизни —
        // преподаватель писал длинный отзыв к домашней работе, случайно кликнул мимо
        // и потерял текст целиком.
        //
        // Esc сознательно оставлен рабочим: это WAI-ARIA-паттерн диалога и осознанный
        // жест, в отличие от случайного клика. Закрыть модалку по-прежнему можно
        // крестиком, кнопкой отмены и Esc.
        //
        // Правило глобальное (обе панели + любые x-filament::modal). Если конкретному
        // действию старое поведение нужно — вернуть точечно:
        // ->closeModalByClickingAway(true) перекрывает этот дефолт.
        Modal::closedByClickingAway(false);

        ArticleView::observe(ArticleViewObserver::class);

        // Обложка витрины переводится в WebP в том же запросе, в котором её
        // загрузили (H3082). Второй рубеж — ежедневная media:covers-to-webp.
        Course::observe(CourseCoverWebpObserver::class);

        // Каскад дат блока курса → будущие занятия Schedule, правило translate
        // (H6369, Phase 4 роадмапа Google-календаря).
        CourseBlock::observe(CourseBlockObserver::class);

        Payment::observe(PaymentObserver::class);

        // Аудит финансовых операций (кто/что/когда правил платёж).
        Payment::observe(PaymentAuditObserver::class);

        // Аудит контура «Расходы ИП» (H4188) — конвенции payment_audits.
        IpExpense::observe(IpExpenseAuditObserver::class);

        // Baseline-телеметрия ремейка кабинета (H962): access.renewal.complete.
        Payment::observe(PaymentTelemetryObserver::class);

        // GC-C1 (H1641): состоявшаяся оплата закрывает сделку. Ранг 4 —
        // только читает денежный переход, пишет в deals/deal_transitions.
        // Инертен, пока crm_pipeline_board ВЫКЛ.
        Payment::observe(PaymentDealBridgeObserver::class);

        // Аудит CRM-воронки (кто/что/когда правил заявку).
        Lead::observe(LeadAuditObserver::class);

        // Аудит библиотеки шаблонов (кто/что/когда правил текст, H1932).
        MessageTemplate::observe(MessageTemplateAuditObserver::class);

        LandingPage::observe(LandingPageObserver::class);

        // Сброс sitemap.xml-кэша при изменении контента, который туда входит.
        LandingPage::observe(SitemapCacheInvalidator::class);
        Course::observe(SitemapCacheInvalidator::class);
        Article::observe(SitemapCacheInvalidator::class);

        // n8n lecture content engine (H1547, Wave 1): публикация лекции →
        // ranked-span нарезка (если флаги ВКЛ); LectureClip → ContentCandidate
        // зеркалирование (всегда, дешёвая идемпотентная запись).
        Lesson::observe(LessonObserver::class);
        LectureClip::observe(LectureClipObserver::class);

        // n8n lecture content engine (H1548, Wave 2): accepted clip → social
        // draft; accepted social draft → PublishSocialPostJob dispatch.
        ContentCandidate::observe(ContentCandidateObserver::class);

        // H2365: site-wide free-intro / trial CTA date on all shop surfaces.
        // Empty source → banner omits the date line (H2760). Never invent a date.
        View::composer('layouts.shop', function ($view): void {
            if (array_key_exists('nextIntro', $view->getData())) {
                return;
            }
            $view->with('nextIntro', NextIntroSession::resolve());
        });

        // Мини-блок «Курсы в записи»: главная, legacy-лендинги и builder-блок
        View::composer(['main', 'promo.show', 'promo.legacy', 'promo.blocks.recorded_courses_block'], function ($view): void {
            if (array_key_exists('recordedCoursesMini', $view->getData())) {
                return;
            }

            // The builder dispatcher only includes valid rows. Other promo layouts
            // render the mini block directly and still need the shared collection.
            if ($view->name() === 'promo.show'
                && ! collect($view->getData()['page']->content ?? [])->contains(
                    fn ($block) => is_array($block)
                        && ($block['type'] ?? null) === 'recorded_courses_block'
                        && is_array($block['data'] ?? null),
                )) {
                return;
            }

            $courses = Cache::remember('recorded_courses_mini_v2', 300, function () {
                return Course::query()
                    ->where('is_visible', true)
                    ->where('format', 'recorded')
                    ->with([
                        'tariffs' => fn ($q) => $q->select(['id', 'course_id', 'price', 'is_active'])->where('is_active', true)->orderBy('price'),
                        'categories:id,name,slug,color',
                    ])
                    ->latest('id')
                    ->limit(24)
                    ->get(['id', 'title', 'slug']);
            });

            $view->with('recordedCoursesMini', $courses);
        });

        // Диск «yandex_disk» — off-site назначение еженедельного бэкапа (WebDAV,
        // тот же аккаунт, что синхронизируется на ПК через десктоп-клиент Яндекс.Диска).
        // Требует YANDEX_DISK_LOGIN/YANDEX_DISK_APP_PASSWORD — см. .env.example.
        Storage::extend('webdav', function ($app, array $config) {
            $client = new Client([
                'baseUri' => $config['baseUri'],
                'userName' => $config['username'] ?? null,
                'password' => $config['password'] ?? null,
                // КРИТИЧНО (прод 22-08-2026): без явного AUTH_BASIC sabre ходит
                // на автонеготиации — первый PUT уходит БЕЗ Authorization
                // (CURLOPT_VERBOSE: «upload completely sent off … < HTTP/1.1
                // 401 Unauthorized»), Яндекс отвечает 401 уже после тела, curl
                // не может переиграть запрос → «necessary data rewind was not
                // possible», а часть фронтендов отвечала 2xx вообще ничего не
                // сохранив («призрачные успехи» всей этой саги). BASIC в
                // первом же запросе снимает весь класс проблем.
                'authType' => Client::AUTH_BASIC,
            ]);

            // 1) Мёртвые стволы TCP: PUT висел с недренируемым Send-Q часами.
            //    Рвём: коннект дольше 30 с; скорость ниже 1 КБ/с дольше 180 с
            //    (здоровая выгрузка ~230 КБ/с порог не задевает).
            // 2) FOLLOWLOCATION выключен: редирект на PUT обязан быть ошибкой,
            //    а не молчаливой сменой метода.
            $client->addCurlSetting(CURLOPT_CONNECTTIMEOUT, 30);
            $client->addCurlSetting(CURLOPT_LOW_SPEED_LIMIT, 1024);
            $client->addCurlSetting(CURLOPT_LOW_SPEED_TIME, 180);
            $client->addCurlSetting(CURLOPT_FOLLOWLOCATION, false);
            // 3) Жёсткий потолок на ВЕСЬ запрос (H3410, прод 24-08-2026): strace
            //    показал TLS sendto() EAGAIN-цикл на застрявшем сокете без
            //    прогресса 30+ минут — дольше, чем должен был пережить
            //    LOW_SPEED_TIME=180. Не отменяет п.1 (тот ловит МЕДЛЕННУЮ
            //    передачу раньше), а подстраховывает на случай, если конкретно
            //    эта EAGAIN-форма стагнации не считается «низкой скоростью» с
            //    точки зрения curl. Часть ≤20 МиБ на здоровом канале укладывается
            //    в секунды; 300 с оставляет щедрый запас и гарантированно рвёт
            //    застрявший сокет раньше следующего docker/cron-тика.
            $client->addCurlSetting(CURLOPT_TIMEOUT, 300);

            $adapter = new WebDAVAdapter($client, $config['prefix'] ?? '');

            return new LaravelFilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });

        // Read-only близнец webdav ТОЛЬКО для probe/guards-ноги (0bn, 15-09-2026).
        // sabre-клиент боевого диска носит PUT-потолок 300 с (п.3 выше), и тот
        // применялся к ЛЮБОМУ запросу диска — включая propFind-листинг, которым
        // backup-fresh (cabinet:probe, cache-miss раз в час) меряет off-site.
        // Стагнация TCP на чтении держала пробу до 300 с, сторож */15 убивал её
        // на 120 с → класс WATCHDOG TIMEOUT (14-09 ×5 + 15-09 repro; watchdog.log),
        // каждый тик = нет результата пробы и нет BetterStack heartbeat.
        // Клиент ниже рвёт ЛЮБОЙ запрос за 45 с: listing читается секунды, а
        // запись через этот диск запрещена контрактом (имя *_readonly_probe).
        Storage::extend('webdav_probe', function ($app, array $config) {
            $client = new Client([
                'baseUri' => $config['baseUri'],
                'userName' => $config['username'] ?? null,
                'password' => $config['password'] ?? null,
                // AUTH_BASIC — по той же причине, что и в боевой ноге выше.
                'authType' => Client::AUTH_BASIC,
            ]);
            $client->addCurlSetting(CURLOPT_CONNECTTIMEOUT, 10);
            $client->addCurlSetting(CURLOPT_LOW_SPEED_LIMIT, 1024);
            $client->addCurlSetting(CURLOPT_LOW_SPEED_TIME, 30);
            $client->addCurlSetting(CURLOPT_FOLLOWLOCATION, false);
            // Жёсткий потолок всего запроса: probe-бюджет. Сторож убивает пробу
            // на 120 с; 45 с здесь рвут застрявшее чтение заведомо раньше и
            // оставляют пробе время на всё остальное (isReachable ловит
            // исключение → «диск недостижим» — штатная soft-находка guard'а).
            $client->addCurlSetting(CURLOPT_TIMEOUT, 45);

            $adapter = new WebDAVAdapter($client, $config['prefix'] ?? '');

            return new LaravelFilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });
    }
}
