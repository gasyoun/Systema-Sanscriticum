<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Пульс кабинета (H1777 + H1794 hardening)
    |--------------------------------------------------------------------------
    |
    | In-process login + surfaces + optional student smoke + public URLs.
    | History → cabinet_probe_runs. TG + optional healthchecks.io.
    |
    | Deferred (explicit non-goals H1794): Playwright browser smoke;
    | auto-restart php-fpm; public status page.
    |
    */

    'ping_url' => (string) env('CABINET_PROBE_PING_URL', ''),

    // Critical alerts (down/recovery). Default ADMIN_TELEGRAM_ID.
    'telegram_chat_id' => env('CABINET_PROBE_TELEGRAM_CHAT_ID', env('ADMIN_TELEGRAM_ID', '')),

    // Soft-only failures (optional surfaces). Empty → same as critical.
    'telegram_soft_chat_id' => env('CABINET_PROBE_TELEGRAM_SOFT_CHAT_ID', ''),

    // Critical down/recovery re-alert spacing.
    'telegram_cooldown_minutes' => (int) env('CABINET_PROBE_TELEGRAM_COOLDOWN', 60),

    // Soft-only path (guards/hybrid). H1941 used minute cooldown; H2335 sticky:
    // same *normalized* soft class is not re-sent until green, optional reminder.
    // A different soft class alerts immediately. --force-alert bypasses.
    // Legacy env CABINET_PROBE_TELEGRAM_SOFT_COOLDOWN is ignored for gating
    // (kept in .env.example as comment only) — use reminder hours instead.
    'telegram_soft_cooldown_minutes' => (int) env(
        'CABINET_PROBE_TELEGRAM_SOFT_COOLDOWN',
        env('CABINET_PROBE_TELEGRAM_COOLDOWN', 60),
    ),

    // Hours before re-nudging the *same* soft/HTTP class while still open (H2335 / H3197).
    // 0 = once until green (quietest). Default 24 ≈ max one TG/day per class.
    'telegram_soft_reminder_hours' => (int) env('CABINET_PROBE_TELEGRAM_SOFT_REMINDER_HOURS', 24),

    // H8562: сколько подряд ЗЕЛЕНЫХ проб закрывают активный soft-инцидент.
    // 1 = прежнее поведение (одна проба снимает). Флап guards/failed-units
    // (*/10 таймер против */15 пробы) дает изолированные ложные зеленые
    // тики — счетчик их переживает. Меньше 1 читается как 1.
    'soft_green_grace_ticks' => (int) env('CABINET_PROBE_SOFT_GREEN_GRACE_TICKS', 2),

    // H8562: сколько секунд перекрывающаяся проба ждет in-flight лок
    // soft-пути, прежде чем промолчать этот тик (single-flight).
    'soft_lock_wait_seconds' => (int) env('CABINET_PROBE_SOFT_LOCK_WAIT_SECONDS', 10),

    // H8835: плановый пульс канала алертов. Тихая здоровая система не шлёт
    // ничего, поэтому «доставки не было» не отличимо от «канал мёртв». Раз в
    // N часов probe отправляет подписанное сообщение и пишет исход в state;
    // находка `alert-lane` (guards:verify) краснеет, когда провал доставки
    // новее последнего успеха. 0 = выключить (phpunit.xml так делает прогон
    // детерминированным: пульс добавляет сообщение в каждый зелёный тик).
    'lane_heartbeat_hours' => max(0, (int) env('CABINET_PROBE_LANE_HEARTBEAT_HOURS', 6)),

    // Durable TG state path. Empty → storage/app/cabinet_probe_tg_state.json
    // (survives optimize:clear). Tests override this; no extra .env key.
    'tg_state_path' => '',

    'cron' => (string) env('CABINET_PROBE_CRON', '*/15 * * * *'),

    'timeout' => (int) env('CABINET_PROBE_TIMEOUT', 15),

    // Keep last N rows in cabinet_probe_runs (prune after each write).
    'history_keep' => (int) env('CABINET_PROBE_HISTORY_KEEP', 500),

    /*
     * H1914: сверять ресурсные предохранители прода (guards:verify) как ещё одну
     * поверхность этой пробы. Пропажа предохранителя после пересборки LXC иначе
     * выясняется только следующей аварией — а у этой команды уже есть история в
     * cabinet_probe_runs и канал в Telegram. critical-находка = critical-тревога,
     * расхождение = soft. Проверка идёт только там, где включён guards:verify
     * (config/server_guards.php).
     */
    'check_server_guards' => (bool) env('CABINET_PROBE_CHECK_GUARDS', true),

    /*
     * 28-08-2026 Tochka TLS incident: платежи лежали четыре дня (25–28-08,
     * cURL error 60 — «Точка» сменила цепочку на Russian Trusted Root CA,
     * отсутствовавший в серверном CA-бандле), а ни одна проверка этого не
     * видела: in-process surfaces ходят на localhost, guards смотрят в файлы
     * и systemd, outbound-TLS не смотрел никто. Проба бьёт в API эквайринга
     * снаружи: ЛЮБОЙ HTTP-ответ (неавторизованный 401/403/404 — нормален)
     * значит, что TLS жив; critical только на падении соединения.
     */
    'check_payment_tls' => (bool) env('CABINET_PROBE_CHECK_PAYMENT_TLS', true),
    'payment_probe_url' => (string) env(
        'CABINET_PROBE_PAYMENT_URL',
        'https://enter.tochka.com/uapi/acquiring/v1.0/payments_with_receipt',
    ),

    /*
     * H37xx: синтетическая проба загрузки ДЗ — «постоянно ломается подача ДЗ»
     * повторялась 3 раза (молчаливый 64MB-порог, OOM сборки PDF, дубли при
     * зависании), а ни одна проверка не трогала реальный upload-путь: все
     * surfaces выше — GET. Пишет один тестовый файл через ту же
     * HomeworkService::recordSubmission(..., finalize: false), что и форма
     * студента, и удаляет его в finally — идемпотентно на каждом прогоне.
     *
     * ВАЖНО: наводить на ВЫДЕЛЕННЫЙ sandbox-урок (никогда на реальный урок
     * настоящего курса) — is_free=true (без грантов/оплаты), homework_enabled=
     * true, homework_closed_at=null. Пусто по умолчанию — проверка тихо
     * пропускается, пока урок не заведён и не назван явно (как TEST_STUDENT_*).
     *
     * НЕ покрывает: php.ini/nginx client_max_body_size на самом проде (это
     * in-process вызов внутри artisan-процесса пробы, не настоящий HTTP через
     * nginx/php-fpm) и CSRF/HTTP-валидацию формы — тот класс инцидента
     * (несовпадение upload_max_filesize/post_max_size с client_max_body_size)
     * эта проба не ловит; она ловит регрессии в самом коде записи (роут/
     * конфиг/диск/БД). Чёрный ящик через реальный HTTP — сознательно deferred,
     * как Playwright выше по файлу.
     */
    'check_homework_upload' => (bool) env('CABINET_PROBE_CHECK_HOMEWORK_UPLOAD', true),

    /*
     * 02-09-2026 инцидент schedule 1620 (курсы 401/399): серии занятий нового
     * учебного года сгенерированы без ссылок, и в TG-чат ушло напоминание
     * «…по ссылке:» без самой ссылки. Кодовый guard (skip-unmarked в
     * zapisi:remind-classes) теперь не отправляет сломанное напоминание, но
     * молча: без этой проверки пустота всплывала бы только на живом занятии.
     * Проба ищет БУДУЩИЕ занятия с группой в TG-чате, у которых на всех трёх
     * уровнях fallback-цепочки (zoom_join_url → link → course.zoom_link) пусто.
     * Soft (не outage): у админа есть время заполнить ссылку до занятия.
     */
    'check_schedule_links' => (bool) env('CABINET_PROBE_CHECK_SCHEDULE_LINKS', true),

    /*
     * H4845: живость reverse-туннеля к Ollama (127.0.0.1:11434, поднимается с
     * GPU-узла). Мёртвый туннель давал только WARN «dense-нога недоступна» в
     * laravel.log — поиск молча деградировал в BM25, тень копила ошибки.
     * Проверка идёт, только если включён потребитель туннеля
     * (KNOWLEDGE_EMBEDDING_DRIVER=ollama / BOT_OLLAMA_SHADOW /
     * BOT_LOCAL_GENERATION), и только в knowledge.tunnel_hours. Soft: студент
     * ответ получает (BM25 / OpenRouter / детерминированный), это деградация,
     * а не outage. Перепроба перед тревогой — от флапа туннеля.
     */
    'check_ollama_tunnel' => (bool) env('CABINET_PROBE_CHECK_OLLAMA_TUNNEL', true),
    'ollama_tunnel_attempts' => 2,
    'ollama_tunnel_pause_seconds' => 2,
    'schedule_links_horizon_days' => (int) env('CABINET_PROBE_SCHEDULE_LINKS_HORIZON_DAYS', 14),

    /*
     | H3803: «прод перестал получать код» — отказ, который не видно.
     |
     | 31-08-2026 протух PAT, вшитый в URL `origin`; `git pull` начал отдавать
     | 401 и уронил deploy.sh. Сайт остался 200, дерево чистым, предохранитель
     | целым — сломалось только поступление нового кода, а на это никто не
     | смотрел. Полчаса auto-deploy падал в лог, который никто не читает.
     |
     | Обе ноги ЛОКАЛЬНЫЕ: проба ходит раз в 15 минут, и `git fetch` из неё
     | привязал бы health-чек к доступности GitHub.
     |
     | fetch_max_age: сколько минут допустимо без УСПЕШНОГО fetch. Auto-deploy
     | ходит каждые 30 минут, поэтому 90 = три пропущенных подряд, а не рябь.
     | Это главная нога: когда fetch падает, ref origin/main замерзает вместе
     | с HEAD, отставание остаётся нулевым, и сравнение HEAD↔origin/main
     | рапортует полное здоровье.
     |
     | behind_max_age: сколько минут коммит может лежать на origin/main
     | недовыложенным. Ловит обратный отказ — fetch работает, деплой нет.
     | Скидка нужна, чтобы только что смерженный PR и деплой в процессе
     | не поднимали тревогу.
     */
    'homework_probe_course_slug' => (string) env('CABINET_PROBE_HOMEWORK_COURSE', ''),
    'homework_probe_lesson_id' => (int) env('CABINET_PROBE_HOMEWORK_LESSON_ID', 0),

    /*
     | H6201: rendered-DOM чек страницы student lesson (инцидент 23–24-12:
     | raw `"` внутри x-data портил HTML, Alpine не маунтился, а HTTP-200
     | smoke оставался зелёным). Проба парсит отданный HTML как браузер:
     | x-data контейнера урока должен содержать полное начальное состояние
     | (seekTo(sec), resumePlayback()), видимый текст — не утечь JS.
     | Урок пробы: пин ниже, иначе homework-факстура, иначе доступный
     | smoke-студенту is_free-урок («free lesson page» из постановки).
     | Невооружённый чек — тихий skip (как homework-проба), не красный
     | кабинет и не coverage_partial: контракт CabinetProbeKanvaFixtureTest
     | требует «вооружённый прогон не предупреждает».
     */
    'check_lesson_rendered_dom' => (bool) env('CABINET_PROBE_CHECK_LESSON_RENDERED', true),
    'lesson_rendered_probe_lesson_id' => (int) env('CABINET_PROBE_LESSON_ID', 0),

    'check_deploy_drift' => (bool) env('CABINET_PROBE_CHECK_DEPLOY_DRIFT', true),
    'deploy_drift_fetch_max_age_minutes' => (int) env('CABINET_PROBE_DEPLOY_DRIFT_FETCH_MAX_AGE', 90),
    'deploy_drift_behind_max_age_minutes' => (int) env('CABINET_PROBE_DEPLOY_DRIFT_BEHIND_MAX_AGE', 60),

    'error_markers' => [
        'Whoops',
        'Server Error',
        'Fatal error',
        'Stack trace',
        'TokenMismatchException',
        'SQLSTATE[',
    ],

    // Guest GETs (no auth) — critical.
    'public_surfaces' => [
        ['uri' => '/login', 'label' => 'public /login', 'severity' => 'critical'],
        ['uri' => '/online', 'label' => 'public /online (vitrine)', 'severity' => 'critical'],
    ],

    // After manager login — critical unless marked soft.
    'surfaces' => [
        ['name' => 'student.dashboard', 'label' => 'manager /dvaram', 'severity' => 'critical'],
        ['name' => 'student.messages', 'label' => 'manager /messages', 'severity' => 'critical'],
        ['name' => 'student.calendar', 'label' => 'manager /calendar', 'severity' => 'critical'],
        ['name' => 'student.open-lessons', 'label' => 'manager /open-lessons', 'severity' => 'critical'],
        ['uri' => '/admin', 'label' => 'filament /admin', 'panel' => true, 'severity' => 'critical'],
    ],

    // Only when features.cabinet_hybrid = true — soft (hybrid chassis optional).
    'hybrid_surfaces' => [
        ['name' => 'student.library', 'label' => 'hybrid /library', 'severity' => 'soft'],
        ['name' => 'student.progress', 'label' => 'hybrid /progress', 'severity' => 'soft'],
        ['name' => 'student.access', 'label' => 'hybrid /access', 'severity' => 'soft'],
    ],

    // After student login (TEST_STUDENT_*) — critical for student path.
    'student_surfaces' => [
        ['name' => 'student.dashboard', 'label' => 'student /dvaram', 'severity' => 'critical'],
        ['name' => 'student.messages', 'label' => 'student /messages', 'severity' => 'critical'],
        ['name' => 'student.open-lessons', 'label' => 'student /open-lessons', 'severity' => 'critical'],
    ],

    /*
     | H4641: канва-факстура студенческой ветки.
     |
     | student.dashboard исполняет kanva-курсор H4435 только когда у
     | smoke-студента есть курс с заголовком семейства канвы
     | (TextbookScale::courseFamilyPublic — «Кочерг…»/«Бю…») + факт
     | посещения. Без этого фатал класса инцидента 10-13.09.2026
     | (unqualified inline FQCN → /dvaram 500, 43 ошибки / 9 студентов /
     | ~3 дня) пробой не ловится: студент без курса-учебника молча
     | проходит мимо ветки.
     |
     | Паттерн homework-факстуры: человек заводит курс (заголовок с
     | «Кочергина», is_active=true) и одну группу ОДИН раз, ID пинается
     | в env. Команда ДОзаводит только недостающие связи smoke-студента
     | (членство в группе, один факт посещения) — идемпотентно.
     | 0 = канва-факстура тихо пропускается.
     |
     | НЕ покрывает: студента с курсом-учебником, у которого НЕТ факта
     | посещения до строки Schedule::where (самая ранняя точка фатала) —
     | эта проба сознательно уходит ДО student_surfaces и заводит факт,
     | чтобы поверх факстуры исполнился весь канва-блок, включая запрос
     | факта и курсоры.
     */
    'kanva_fixture_course_id' => (int) env('CABINET_PROBE_KANVA_COURSE_ID', 0),

    // Ops runbook appended to TG alerts.
    'runbook' => [
        'ssh root@193.232.229.92',
        'cd /var/www/html && php artisan cabinet:probe',
        'systemctl status php8.3-fpm nginx --no-pager',
        'df -h /',
        'tail -n 50 storage/logs/laravel.log',
    ],

    /*
     * H2148 C: outbound soft-alert webhook (default OFF).
     * When set, cabinet:probe POSTs JSON after a soft-only alert passes cooldown
     * (same gate as soft TG). n8n / GitHub / agent runner consumes it.
     * See docs/ops/SOFT_ALERT_WEBHOOK.md.
     */
    'soft_webhook_url' => (string) env('SOFT_ALERT_WEBHOOK_URL', ''),
    'soft_webhook_secret' => (string) env('SOFT_ALERT_WEBHOOK_SECRET', ''),
    'soft_webhook_timeout' => (int) env('SOFT_ALERT_WEBHOOK_TIMEOUT', 8),
    'lane_ping_url' => (string) env('CABINET_PROBE_LANE_PING_URL', ''),
];
