<?php

use danog\MadelineProto\API;

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'tochka' => [
        // env('...', default) НЕ применяет default к пустой строке — а .env.example
        // держит TOCHKA_API_URL= пустым. Пустой URL → scheme-less запрос → Guzzle
        // RequestException «scheme "" is not allowed» (НЕ ConnectionException, ловля в
        // PaymentController её не перехватывает) → 500 на всём checkout в CI (#271).
        // ?: заставляет пустую строку тоже падать в дефолт. Домен публичный, не секрет.
        'url' => env('TOCHKA_API_URL') ?: 'https://enter.tochka.com/uapi/acquiring/v1.0',
        'token' => env('TOCHKA_API_TOKEN'),
        // PQC inventory 05-12: .env.example declares TOCHKA_WEBHOOK_PUBLIC_KEY;
        // without this key the env value is dead and the hardcoded JWK in
        // WebhookController stays in force. Empty string keeps that fallback.
        'webhook_public_key' => env('TOCHKA_WEBHOOK_PUBLIC_KEY', ''),
        'customer_code' => env('TOCHKA_CUSTOMER_CODE'),
        // merchantId торговой точки (15 цифр). Обязателен, если у ИП > 1 retailer'а в Точке,
        // иначе банк сам выбирает первую попавшуюся — а от выбора зависит «адрес сайта» в чеке.
        // Пусто → не передаём поле в payload (старое поведение для одной merchant'ы).
        'merchant_id' => env('TOCHKA_MERCHANT_ID'),
        // Фискализация (Create Payment Operation With Receipt). Реквизиты merchant-specific —
        // подтвердить у бухгалтера/в кабинете Точки до боевой проверки.
        'tax_system_code' => env('TOCHKA_TAX_SYSTEM_CODE'), // СНО: usn_income | usn_income_outcome | osn | patent | ...
        'vat_type' => env('TOCHKA_VAT_TYPE', 'none'),       // ставка НДС позиции; в чеке «не облагается» → none
        'open_banking_url' => env('TOCHKA_OPEN_BANKING_URL') ?: 'https://enter.tochka.com/uapi/open-banking/v1.0',
        'balance_cache_seconds' => (int) env('TOCHKA_BALANCE_CACHE_SECONDS', 60),

        // H4672: SLI-only RSA public key (JWK), tried ONLY as a fallback when
        // the real Tochka signature fails to verify — never replaces it. Signs
        // the daily synthetic-pay probe's mocked webhook so it exercises the
        // real signature-verification code path without a live bank key.
        // Empty → fallback path is a no-op (real webhooks unaffected either way).
        'sli_webhook_public_key' => env('TOCHKA_SLI_WEBHOOK_PUBLIC_KEY', ''),
    ],

    // Digital Kassa API v2.1 — фискализация чеков вместо облачной кассы Точки
    // (флаг features.digitalkassa_receipts). Эквайринг остаётся в Точке; чек прихода
    // пробивается после вебхука оплаты (IssueDigitalKassaReceiptJob).
    // Спека: https://api.digitalkassa.ru/v2.1/doc
    'digitalkassa' => [
        'url' => env('DIGITALKASSA_API_URL') ?: 'https://api.digitalkassa.ru/v2.1',
        'actor_id' => env('DIGITALKASSA_ACTOR_ID'),
        'actor_token' => env('DIGITALKASSA_ACTOR_TOKEN'),
        'c_group_id' => env('DIGITALKASSA_C_GROUP_ID'),
        // Тег 1055 СНО: 1 ОСН | 2 УСН доход | 4 УСН доход−расход | 16 ЕСХН | 32 ПСН.
        'taxation' => (int) env('DIGITALKASSA_TAXATION', 2),
        // Тег 1199 ставка НДС позиции: 6 — «НДС не облагается» (паритет с TOCHKA_VAT_TYPE=none).
        'vat' => (int) env('DIGITALKASSA_VAT', 6),
        // Тег 1187 место расчётов — один из billing_place_list группы касс (GET /c_groups/{id}).
        'billing_place' => env('DIGITALKASSA_BILLING_PLACE') ?: 'https://samskrte.ru/',
        // Тег 1011 часовая зона: 2 — МСК.
        'timezone' => (int) env('DIGITALKASSA_TIMEZONE', 2),
    ],

    'lesson_sync' => [
        'secret' => env('LESSON_SYNC_SECRET'),
    ],

    // Курс валют для конвертации выплат преподавателям (PayPal, USD/EUR).
    // exchangerate.host: бесплатный тариф, исторические курсы по дате, есть RUB
    // (в отличие от ECB, который не публикует курс рубля с 01.03.2022).
    // Пусто → авто-подтягивание выключено, курс вводится вручную
    // (см. App\Services\CurrencyRateProvider).
    'exchangerate' => [
        'key' => env('EXCHANGERATE_HOST_KEY'),
    ],

    'n8n' => [
        'payments_webhook' => env('N8N_PAYMENTS_WEBHOOK_URL'),
        // Header Auth on n8n «АДМИНКА+ТАБЛИЦА ОПЛАТ» webhook (H1960 / C03).
        // Sent as X-Webhook-Secret; empty → caller omits header (dev only).
        'payments_webhook_secret' => env('N8N_PAYMENTS_WEBHOOK_SECRET'),
        'schedule_sheet_webhook' => env('N8N_SCHEDULE_SHEET_WEBHOOK'),
        // Ре-триггер Zoom-вебхука для отложенного урока (грамматические группы):
        // Laravel перезапускает n8n «ZOOM + АДМИНКА» исходным payload + lesson_name.
        'zoom_webhook_url' => env('N8N_ZOOM_WEBHOOK_URL'),
        // Секрет для входящего вебхука «лид дошёл до шага бота» (POST /api/webhooks/lead-step).
        // Пусто → эндпоинт всегда отвечает 403 (выключен).
        'lead_step_secret' => env('N8N_LEAD_STEP_SECRET'),
        // Секрет входящего вебхука баллов экзамена «Санка» из Google-таблицы
        // (POST /api/webhooks/exam-scores). Пусто → 403 (выключен).
        'exam_scores_secret' => env('N8N_EXAM_SCORES_SECRET'),
        // Ежемесячный пост «сейчас идут курсы» в ВК/ТГ: Laravel шлёт готовый
        // payload в этот n8n-вебхук, n8n постит. Секрет уходит в X-Webhook-Secret.
        'monthly_schedule_webhook' => env('N8N_MONTHLY_SCHEDULE_WEBHOOK'),
        'monthly_schedule_secret' => env('N8N_MONTHLY_SCHEDULE_SECRET'),
        // H5184 N07 — churn-сигналы «студент застыл» (edtech:churn-signals):
        // POST JSON в этот n8n-вебхук, секрет уходит в X-Webhook-Secret.
        'churn_webhook' => env('N8N_CHURN_WEBHOOK_URL'),
        'churn_webhook_secret' => env('N8N_CHURN_WEBHOOK_SECRET'),
        // «Нарежь лекцию на клипы» (H1452): Laravel шлёт лекцию + AI-таймкод-спаны
        // в этот n8n-вебхук (сам ffmpeg/VK-аплоад — вне Laravel), секрет — в
        // X-Webhook-Secret. Callback обратно защищён отдельным секретом.
        'clip_extract_webhook' => env('N8N_CLIP_EXTRACT_WEBHOOK'),
        'clip_extract_secret' => env('N8N_CLIP_EXTRACT_SECRET'),
        'clip_callback_secret' => env('N8N_CLIP_CALLBACK_SECRET'),
        // Плашки занятий: n8n забирает список готовых плашек и отчитывается о
        // доставке на Google Диск (GET/POST /api/lesson-banners/*). Секрет — в
        // X-Webhook-Secret. Пусто → эндпоинты отвечают 403 (выключены).
        'lesson_banners_secret' => env('N8N_LESSON_BANNERS_SECRET'),
        // Рилсы-автопостинг: n8n забирает действующий VK ID user-токен перед
        // загрузкой видео (GET /api/n8n/vk-token). Обновляет токен только прод.
        // Секрет — в X-Webhook-Secret. Пусто → 403 (выключено).
        'vk_token_secret' => env('N8N_VK_TOKEN_SECRET'),
        // Content engine Wave 2 (H1548): один социальный пост — ВК-стена
        // (с прикреплённым клипом) + зеркало в ТГ-канал — тот же
        // webhook-forward паттерн, что monthly_schedule/clip_extract.
        'social_post_webhook' => env('N8N_SOCIAL_POST_WEBHOOK'),
        'social_post_secret' => env('N8N_SOCIAL_POST_SECRET'),
    ],

    // Входящий email-канал поддержки (H3462): секрет пути вебхука
    // POST /api/webhooks/inbound-email/{secret}. Пусто → эндпоинт всегда 403
    // (выключен, fail-closed — как verify.max.magnet).
    'inbound_email' => [
        'webhook_secret' => env('INBOUND_EMAIL_WEBHOOK_SECRET'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),

        // H4392: чат «Институт» — еженедельный пост «Кто на чём закончил»
        // (care:weekly-finish). Пусто → команда отказывает явно, не молчит.
        'institute_chat_id' => env('TELEGRAM_INSTITUTE_CHAT_ID', ''),

        // Отдельный бот ДЛЯ СТУДЕНЧЕСКОГО КАБИНЕТА: привязка аккаунта, ИИ-куратор
        // и личные уведомления студенту. Заведён отдельно, потому что основной
        // бот занят в служебных чатах (кураторы/маркетологи/онбординг).
        // Пусто → используется основной бот выше (обратная совместимость).
        'student_bot_token' => env('STUDENT_TELEGRAM_BOT_TOKEN'),
        'student_bot_username' => env('STUDENT_TELEGRAM_BOT_USERNAME'),

        // 10-12-2026: кабинет-бот @samskrtamru_bot идёт через tg-fanout на .91
        // (Telegram → релей → tg-fanout → Laravel + n8n ТУКАН). Пусто — штатный
        // /api/telegram/webhook. Если задан, telegram:webhooks считает его
        // эталоном и --set его не перезаписывает.
        'cabinet_webhook_url' => env('TELEGRAM_CABINET_WEBHOOK_URL', ''),

        // Секрет подписи легаси бот-вебхука (/api/telegram/webhook). Пусто →
        // проверка отключена (см. App\Http\Middleware\VerifyTelegramBotWebhook).
        'bot_webhook_secret' => env('TELEGRAM_BOT_WEBHOOK_SECRET'),

        'admin_id' => env('ADMIN_TELEGRAM_ID'),

        // Owner-only тестового режима (features.bot_owner_only): числовой
        // telegram id владельца, которому одному бот отвечает на время отладки.
        // Пусто → owner-only ничего не блокирует (fail-open).
        'owner_telegram_id' => env('BOT_OWNER_TELEGRAM_ID', ''),

        // Оператор дожима (решение MG 24-08-2026): числовой chat_id получателя
        // будничной 10:00 сводки dozhim:notify-operator. Пусто → фолбэк на
        // первого User роли manager с привязанным telegram_id (см.
        // DozhimNotifyOperatorCommand::recipient()).
        'dozhim_operator_tg_chat_id' => env('DOZHIM_OPERATOR_TG_CHAT_ID'),
        // Чат кураторов: общий group chat, куда добавлен основной бот.
        // Пусто → curator-уведомления отключены (см. App\Services\CuratorNotifier).
        'curators_chat_id' => env('TELEGRAM_CURATORS_CHAT_ID'),
        // Дополнительные чаты, где /zhdun-stats показывает раскладку ждуна
        // (в дополнение к curators_chat_id), через запятую. Пусто → только
        // curators_chat_id (см. App\Services\Telegram\WaitlistBotService).
        'zhdun_stats_chat_ids' => array_values(array_filter(array_map(
            fn (string $id): string => trim($id),
            explode(',', (string) env('TELEGRAM_ZHDUN_STATS_CHAT_IDS', ''))
        ))),
        // Чат маркетологов: group chat для уведомлений о новых лидах.
        // Пусто → уведомления о лидах отключены (см. App\Services\LeadNotifier).
        'marketers_chat_id' => env('TELEGRAM_MARKETERS_CHAT_ID'),
        // Чат онбординга: куда падают «первый вход в кабинет» + еженедельная сводка
        // по не зашедшим. Пусто → отключено (см. App\Services\OnboardingNotifier).
        'onboarding_chat_id' => env('TELEGRAM_ONBOARDING_CHAT_ID'),
    ],

    'telegram_support' => [
        'enabled' => (bool) env('TELEGRAM_SUPPORT_ENABLED', false),
        'api_id' => env('TELEGRAM_SUPPORT_API_ID'),
        'api_hash' => env('TELEGRAM_SUPPORT_API_HASH'),
        'session' => env('TELEGRAM_SUPPORT_SESSION', storage_path('app/telegram-support/session.madeline')),
        'history_limit' => (int) env('TELEGRAM_SUPPORT_HISTORY_LIMIT', 50),
        'dialog_limit' => (int) env('TELEGRAM_SUPPORT_DIALOG_LIMIT', 20),
        // H4416 (root cause 08-09-2026): getDialogIds() аккаунта-персоны возвращает
        // 3199 диалогов в порядке, далёком от свежести (топ-30 — старые июльские
        // DM-чаты), а legacy-окно брало первые dialog_limit штук. Личные DM
        // перестали попадать в опрос (аутедж 31-08…08-09, кейс Елены Безрядиной),
        // группы выживали только через tech_group_peers. Теперь опрашиваемых
        // пиров собирает союз: активные известные чаты из БД (это окно), потом
        // allowlist, потом legacy MP-окно (для бренд-новых чатов, которых в БД
        // ещё нет). 0 — выключить БД-союз (наследное поведение).
        'known_chat_window_days' => (int) env('TELEGRAM_SUPPORT_KNOWN_CHAT_WINDOW_DAYS', 14),
        // Потолок пиров из БД-союза за один минутный заход (RPC-бюджет).
        'known_chat_poll_limit' => (int) env('TELEGRAM_SUPPORT_KNOWN_CHAT_POLL_LIMIT', 120),
        // Суточный catch-up (--catch-up-days): полный обмет всех чатов с
        // активностью за N дней — страховка для чата, ожило ли после долгой
        // паузы и не попало ни в минутное окно, ни в MP-топ.
        'catchup_days' => (int) env('TELEGRAM_SUPPORT_CATCHUP_DAYS', 60),
        'profile_backfill_limit' => (int) env('TELEGRAM_SUPPORT_PROFILE_BACKFILL_LIMIT', 20),
        'client_class' => env('TELEGRAM_SUPPORT_CLIENT_CLASS') ?: API::class,
        // Минут без успешного синка, после которых сессия считается протухшей
        // (и SupportObservability, и telegram-support:healthcheck читают отсюда —
        // один порог, не два разных магических числа).
        'stale_after_minutes' => (int) env('TELEGRAM_SUPPORT_STALE_AFTER_MINUTES', 15),
        // Досыл ответов куратора идёт ВНУТРИ захода синка (см.
        // PendingSupportReplyDrainer): из воркера очереди MadelineProto не
        // работает в принципе. batch — потолок сообщений за заход, чтобы досыл
        // не съедал минутный слот; max_attempts — после скольких неудач
        // сообщение помечается недоставленным и ждёт ручного досыла, вместо
        // того чтобы перемалывать сессию на каждом заходе.
        'pending_delivery_batch' => (int) env('TELEGRAM_SUPPORT_PENDING_DELIVERY_BATCH', 20),
        'pending_delivery_max_attempts' => (int) env('TELEGRAM_SUPPORT_PENDING_DELIVERY_MAX_ATTEMPTS', 3),
        // Через сколько минут ожидающий доставки ответ куратора считается
        // подзависшим и получает в ленте формулировку «дольше обычного».
        // Держите заметно выше периода синка (минута): доставка теперь идёт его
        // заходами, и слишком низкий порог красил бы «дольше обычного» ответы,
        // которые просто ждут своей очереди. Это оттенок текста, а не отдельное
        // состояние доставки.
        'pending_stale_after_minutes' => (int) env('TELEGRAM_SUPPORT_PENDING_STALE_AFTER_MINUTES', 15),
        // Потолок времени одного захода синка (секунды, 0 — без потолка).
        // Зависший заход обязан умереть РАНЬШЕ, чем протухнет замок
        // ->withoutOverlapping() планировщика: иначе на одной MTProto-сессии
        // окажутся два экземпляра, каждый со своим IPC-демоном. Kernel::schedule()
        // выводит TTL замка отсюда, так что инвариант держится сам.
        'sync_timeout_seconds' => (int) env('TELEGRAM_SUPPORT_SYNC_TIMEOUT_SECONDS', 120),
        // After a watchdog kill the daemon is reaped. Immediate retry cold-starts
        // the same DC and, on a transient stall, dies at 120 s again (H2988:
        // 18 kills / ~100 min). 0 disables the skip. Does not raise the ceiling.
        'sync_timeout_cooldown_seconds' => (int) env('TELEGRAM_SUPPORT_SYNC_TIMEOUT_COOLDOWN_SECONDS', 600),
        // H3380: текст ack'а автоответчика («приняли, ответим») и cooldown-окно
        // в часах: пока в чате есть исходящее моложе окна, ack не шлётся.
        'auto_ack_text' => env(
            'TELEGRAM_SUPPORT_AUTO_ACK_TEXT',
            "Намасте!\n\nПолучили ваше сообщение и уже разбираемся. Ответим в течение рабочего дня.",
        ),
        // H6767: пул одобренных парафраз ack'а (флаг support_reply_variant_sampling,
        // default OFF). Разделитель «||»: в текстах есть точки и запятые, но не
        // двойная труба. Пусто (по умолчанию) — ack один, поведение прежнее.
        // Варианты — выверенная копия человека (черновик: docs/SUFLER_ACK_VARIANTS_DRAFT_*.md),
        // не свободная генерация; пока пул не одобрен MG — держать пустым.
        'auto_ack_variants' => array_values(array_filter(array_map(
            'trim',
            explode('||', (string) env('TELEGRAM_SUPPORT_AUTO_ACK_VARIANTS', '')),
        ), static fn (string $text): bool => $text !== '')),
        'auto_ack_cooldown_hours' => (int) env('TELEGRAM_SUPPORT_AUTO_ACK_COOLDOWN_HOURS', 6),
        // H3380 v2.2: входящие старше этого возраста (часов) не порождают ни
        // автоответа, ни подсказки — первичный history-забор новой сессии
        // приносит месяцы старых сообщений, реагировать на них нельзя.
        //
        // H3765 A2: потолок расщеплён надвое, потому что цена ошибки у половин
        // разная. Автоответ уходит СТУДЕНТУ — просроченный ответ на вопрос
        // двухдневной давности хуже молчания, поэтому строгие 6 ч остаются.
        // Подсказка уходит КУРАТОРУ и студенту не видна — здесь худший исход
        // это лишняя строка в чате куратора, поэтому окно шире (24 ч) и
        // переживает перебой приёма (перезапуск сессии, watchdog-убийство),
        // после которого сутки вопросов иначе уходили бы в тишину.
        //
        // Перепись A1 (support:ingest-latency-report, 31-08-2026) показала, что
        // расширение вернёт немного: из 1072 stale-пропусков за 30 дней в полосе
        // 6–24 ч лежат 30, остальное — дозабор истории возрастом от суток до
        // трёх лет. Ставка здесь на устойчивость к перебоям, а не на объём.
        'auto_reply_max_age_hours' => (int) env('TELEGRAM_SUPPORT_AUTO_REPLY_MAX_AGE_HOURS', 6),
        'hint_max_age_hours' => (int) env('TELEGRAM_SUPPORT_HINT_MAX_AGE_HOURS', 24),
        // H5776, политика v1 (policy/sufler.policy.yml) — machinery потолков
        // автономной отправки суфлёра. max_steps_per_ticket: сколько
        // автоотправок на один чат в скользящем окне; нарушение = авто-стоп
        // с трейсом (dm_ceiling_stop) и маршрут куратору.
        'sufler_max_steps_per_ticket' => (int) env('SUFLER_MAX_STEPS_PER_TICKET', 8),
        'sufler_steps_window_hours' => (int) env('SUFLER_STEPS_WINDOW_HOURS', 24),
        // tokens_per_ticket: monthly_allowance даёт MG (политика: поле TBD) —
        // ПОКА ЧИСЛА НЕТ, ключ пуст и потолок токенов disabled, а флаги пилота
        // остаются OFF. Заполнять вместе с monthly_allowance от MG.
        'sufler_tokens_per_ticket' => env('SUFLER_TOKENS_PER_TICKET'),
        // H3380 v2: тёплый ответ на чистое приветствие («Намасте!») — один раз
        // за то же cooldown-окно чата. Благодарности молча не отвечаются.
        'auto_greeting_text' => env(
            'TELEGRAM_SUPPORT_AUTO_GREETING_TEXT',
            "Намасте!\n\nРады вас видеть. Напишите, по какому курсу или расписанию вопрос — с радостью поможем.",
        ),
        // H3542: приглашение связать Telegram с кабинетом (support_dm_link_invite).
        // {url} заменяется на одноразовую capability-ссылку; текст — выверенный
        // канреплай, править только осознанно (не свободная генерация).
        'link_invite_text' => env(
            'TELEGRAM_SUPPORT_LINK_INVITE_TEXT',
            "Намасте!\n\nВаш вопрос дошёл до нас. Бот отвечает мгновенно тем, чей Telegram связан с личным кабинетом школы.\n\nСвяжите их за минуту: откройте ссылку и укажите вашу почту.\n{url}\n\nЕсли аккаунта ещё нет — он создастся автоматически, бесплатно и без пароля. После связывания бот начнёт отвечать сам, а куратор будет видеть ваш курс.",
        ),
        // Повторное приглашение тому же контакту не раньше этого окна (часы);
        // по умолчанию неделя — «никогда не спрашиваем второй раз подряд».
        'link_invite_cooldown_hours' => (int) env('TELEGRAM_SUPPORT_LINK_INVITE_COOLDOWN_HOURS', 168),
        // Ссылка-приглашение живёт столько часов; после истечения следующий
        // возможный запрос порождает новую ссылку (токен перегенерируется).
        'link_token_ttl_hours' => (int) env('TELEGRAM_SUPPORT_LINK_TOKEN_TTL_HOURS', 336),
        // Auto-heal IPC hang (01.08.2026): healthcheck → recover (kill worker,
        // clear ipc/locks, unlock madeline-session, one sync). Default OFF —
        // flip TELEGRAM_SUPPORT_AUTO_HEAL=true on prod after smoke.
        'auto_heal' => (bool) env('TELEGRAM_SUPPORT_AUTO_HEAL', false),
        'auto_heal_cooldown_minutes' => (int) env('TELEGRAM_SUPPORT_AUTO_HEAL_COOLDOWN_MINUTES', 30),
        // Очередь «Техника» — канон в config/support_tech.php; зеркало здесь
        // для чтения из services.telegram_support.* (см. TechnicalIssueRouter).
        'tech_assignee_user_id' => env('SUPPORT_TECH_ASSIGNEE_USER_ID')
            ? (int) env('SUPPORT_TECH_ASSIGNEE_USER_ID')
            : null,
        'tech_group_peers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TELEGRAM_SUPPORT_TECH_GROUP_PEERS', '')),
        ))),
        'username' => ltrim((string) env('TELEGRAM_SUPPORT_USERNAME', ''), '@') ?: null,
        // H5709: username-ы ботов (без @), чьи входящие сообщения исключаются
        // из подсчёта вопросов (например, «Вестник» в чате заботы).
        'bot_usernames' => array_values(array_filter(array_map(
            static fn (string $u): string => mb_strtolower(ltrim(trim($u), '@')),
            explode(',', (string) env('TELEGRAM_SUPPORT_BOT_USERNAMES', 'samskrte_bot')),
        ))),
    ],

    // H4691: shared sentinel breaker over the MTProto watchdog-kill loop
    // (App\Services\Telegram\MadelineSyncBreaker). The budget/freeze logic is the
    // Uprava library deployed on .92; a missing library = fail-open (cooldown only).
    'sentinel_breaker' => [
        'enabled' => (bool) env('SENTINEL_BREAKER_ENABLED', true),
        'bin' => env('SENTINEL_BREAKER_BIN', '/usr/local/lib/sentinel-breaker/sentinel_breaker.py'),
        'python' => env('SENTINEL_BREAKER_PYTHON', 'python3'),
        'state_dir' => env('SENTINEL_BREAKER_STATE_DIR', storage_path('app/sentinel-breaker')),
    ],

    // Track B harvester (Uprava/docs/DECISIONS_telegram_harvester.md, D1-D3).
    // Reuses the SAME MadelineProto session/credentials as telegram_support
    // (one account, one session) — this block only carries harvester-specific
    // behaviour. Never run telegram-harvest:sync concurrently with
    // telegram-support:sync (a second parallel session triggers AUTH_RESTART).
    'telegram_harvest' => [
        'enabled' => (bool) env('TELEGRAM_HARVEST_ENABLED', false),
        'daily_enabled' => (bool) env('TELEGRAM_HARVEST_DAILY_ENABLED', false),
        'daily_cron' => env('TELEGRAM_HARVEST_DAILY_CRON', '15 5,17 * * *'),
        // Own telegram_support_accounts row → cursor namespace separate from 'support'.
        'account_name' => env('TELEGRAM_HARVEST_ACCOUNT_NAME', 'harvester'),
        'history_limit' => (int) env('TELEGRAM_HARVEST_HISTORY_LIMIT', 200),
        // Comma-separated peer list (@usernames or numeric ids); NOT the 20-dialog support cap.
        'peers' => array_values(array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_HARVEST_PEERS', ''))))),
        // Optional JSON file with a managed peer list (merged with the env list).
        'peers_file' => env('TELEGRAM_HARVEST_PEERS_FILE'),
        // OUT-OF-GIT raw store (PII-bearing). Points at the corpus repo's gitignored
        // data/raw/ dir or an external workspace — never inside the Systema repo.
        // `?:` (not env's 2nd arg) so an empty TELEGRAM_HARVEST_STORE_PATH= still
        // falls back to the default; env(key, default) keeps the '' and the writer
        // would then build paths from filesystem root (/corpus/… → mkdir denied).
        'store_path' => env('TELEGRAM_HARVEST_STORE_PATH') ?: storage_path('app/telegram-harvest/raw'),
        // H3411: 19-24-08-2026 a manual root-invoked run left ors_faq_peers.json
        // root:root 640 under store_path — both daily www-data cron runs then hit
        // Permission-denied until a human ran `chown -R www-data storage/app/telegram-harvest`
        // (docs/SERVER_SOFT_ALERT_PLAYBOOK.md incident log). SyncTelegramHarvest
        // checks/reclaims ownership against this pair, never against the running uid.
        'expected_owner' => env('TELEGRAM_HARVEST_EXPECTED_OWNER', 'www-data'),
        'expected_group' => env('TELEGRAM_HARVEST_EXPECTED_GROUP', 'www-data'),
        // Через сколько часов снимок состава чата считается протухшим (0 —
        // не помечать). Снимок пишет часовой telegram-harvest:roster-groups, и
        // при любом его сбое СТАРЫЙ файл остаётся лежать как есть — дашборд
        // «Записи (бот)» помечает такой снимок, а не выдаёт за текущий.
        'roster_stale_after_hours' => (int) env('TELEGRAM_HARVEST_ROSTER_STALE_AFTER_HOURS', 6),
        // Через сколько часов молчания в чате (нет новых сообщений в corpus)
        // дашборд предупреждает о возможной поломке вебхука (0 — не мерить).
        // Дорожка сообщений — Bot API webhook, она независима от MTProto-сессии,
        // и её молчание внешне неотличимо от «в чате просто тихо».
        'corpus_silence_after_hours' => (int) env('TELEGRAM_HARVEST_CORPUS_SILENCE_AFTER_HOURS', 48),
        // Потолок времени одного прохода telegram-harvest:roster-groups (секунды,
        // 0 — без потолка). Заметно больше, чем у support-синка: проход обходит
        // все группы, а getPwrChat по супергруппе идёт рекурсивным алфавитным
        // поиском. Kernel::schedule() выводит TTL замка отсюда — зависший проход
        // обязан умереть раньше, чем замок протухнет и пустит второй экземпляр.
        'roster_timeout_seconds' => (int) env('TELEGRAM_HARVEST_ROSTER_TIMEOUT_SECONDS', 600),
        // H3411: потолок времени одного прохода telegram-harvest:sync (секунды,
        // 0 — без watchdog). Тот же shared-session watchdog/reaper паттерн, что
        // у telegram_support.sync_timeout_seconds — если проход зависает
        // (демон MadelineProto залипает в D-state и не реагирует на SIGTERM),
        // watchdog убивает демон, снимает lock и артефакты IPC, и на cooldown
        // секунд блокирует следующий запуск, чтобы не долбить зависшую сессию.
        'sync_timeout_seconds' => (int) env('TELEGRAM_HARVEST_SYNC_TIMEOUT_SECONDS', 120),
        'sync_timeout_cooldown_seconds' => (int) env('TELEGRAM_HARVEST_SYNC_TIMEOUT_COOLDOWN_SECONDS', 600),
        // H4461: wall-clock budget for ONE sync pass, in seconds (0 = unbounded).
        // The pass fetches peer-by-peer and checkpoints (store + cursor) after
        // every completed peer, so a budget stop — or a watchdog kill — keeps
        // everything fetched so far and the next run resumes from cursors.
        // Keep below sync_timeout_seconds so the budget, not the SIGALRM kill,
        // is what ends a long pass; the twice-daily cadence catches up the
        // remaining peers across runs.
        'sync_budget_seconds' => (int) env('TELEGRAM_HARVEST_SYNC_BUDGET_SECONDS', 0),
        // Anti-ban: randomized inter-peer delay bounds in seconds (default 0/0 → no
        // sleep, so tests/CI never pause). Raise on a real host to look less bot-like.
        'peer_delay_min' => (int) env('TELEGRAM_HARVEST_PEER_DELAY_MIN', 0),
        'peer_delay_max' => (int) env('TELEGRAM_HARVEST_PEER_DELAY_MAX', 0),
        // D11 override (Track C, Uprava/docs/DECISIONS_telegram_harvester.md): peers
        // (@username or numeric id) for which the MadelineProto historical backfill
        // ALSO downloads the actual media file (D4's metadata-only default stands
        // unchanged for every other Track B peer).
        'media_download_peers' => array_values(array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_HARVEST_MEDIA_DOWNLOAD_PEERS', ''))))),
    ],

    // Канал-очередь @rusamskrtam (H3930, Phase 1): story_posts + издатель.
    // Бот — магнит-бот из MarketingSetting.tg_bot_token (маратон-издатель),
    // НЕ кабинетный @samskrtamru_bot и НЕ @zapisi_ORSbot (FINDINGS §651:
    // один бот на одну поверхность, всегда getChat-проба перед первым постом).
    // queue_path — каталог с файлами очереди Uprava content/queue (*.md) на
    // этом хосте; пусто = stories:import-queue требует явный --path.
    'telegram_story' => [
        'channel_chat_id' => env('TELEGRAM_STORY_CHANNEL_CHAT_ID', ''),
        'queue_path' => env('TELEGRAM_STORY_QUEUE_PATH', ''),
        'default_publish_hour' => (int) env('TELEGRAM_STORY_DEFAULT_PUBLISH_HOUR', 9),
        // Потолок захода сториз-лейна (H3964): TTL madeline-session-лока для
        // stories:publish-story выводится из него тем же madelineSessionLockMinutes(),
        // что и у support/harvest — сессия одна, граница одна.
        'stories_timeout_seconds' => (int) env('TELEGRAM_STORY_STORIES_TIMEOUT_SECONDS', 120),
        // MTProto-вызовы сториз — отдельным standalone-процессом
        // (scripts/stories_lane_worker.php): из-под artisan Amp-цикл MP v8
        // падает DriverSuspension'ом, standalone работает (замер 03-09-2026).
        // false — прямые вызовы в этом же процессе (тесты с фейк-клиентом).
        'subprocess_lane' => (bool) env('TELEGRAM_STORY_SUBPROCESS_LANE', true),
    ],

    // Anons publishing v2 (H5049): declarative manifests, idempotent
    // publications, visible CTA plaques burned into pixels.
    'anons' => [
        // TTF для CTA-плашки (кириллица). null → env ANONS_CTA_FONT →
        // известные системные пути (DejaVu на Linux) → ASCII-fallback GD.
        'cta_font' => env('ANONS_CTA_FONT'),
        // Потолок попыток на один destination-run до blocked (fail-closed).
        'max_attempts' => (int) env('ANONS_MAX_ATTEMPTS', 3),
    ],

    // ВХОДНОЙ УЗЕЛ вебхуков Telegram — общий для ВСЕХ ботов: кабинетного,
    // лид-магнитного, ботов лендингов и @zapisi_ORSbot.
    //
    // Зачем отдельный блок. Telegram не может достучаться до прода напрямую:
    // входящие из его подсетей не проходят, при том что сайт снаружи открыт и
    // вебхуки Точки доходят. Поэтому апдейты принимает промежуточный nginx на
    // зарубежном хосте и уводит их внутрь обратным SSH-туннелем. Пока этот адрес
    // не хранился нигде (команды строили URL строго из app.url, а кабинетный бот
    // регистрировался руками), переезд узла молча терял ботов: 22.07.2026
    // @zapisi_ORSbot остался на умершем входе и пять дней не получал сообщений,
    // хотя кабинетного перерегистрировали. Разбор —
    // docs/telegram-userbot-inventory.md §4.3.
    'telegram_webhook' => [
        // Пусто → app.url (dev и случай восстановленного прямого канала).
        'base_url' => env('TELEGRAM_WEBHOOK_BASE_URL'),
        // Сертификат входного узла, если он самоподписанный: такой вебхук Telegram
        // примет только вместе с загруженным файлом. Пусто → ничего не грузим.
        // Прикладывается ТОЛЬКО когда задан base_url (см. App\Support\TelegramWebhooks).
        'certificate' => env('TELEGRAM_WEBHOOK_CERTIFICATE'),
    ],

    // Track C (@zapisi_ORSbot). Токен/username/секрет живут в MarketingSetting
    // (админка), здесь — только поведение приёма апдейтов.
    //
    // Апдейты забирает long polling (zapisi:poll), а не вебхук: Telegram не может
    // достучаться до прода — входящие из его подсетей не проходят, при том что
    // сайт снаружи открывается и вебхуки Точки доходят (разбор 27.07.2026 в
    // docs/telegram-userbot-inventory.md §4.3). Исходящий канал до Telegram уже
    // обеспечен sshuttle-туннелем, поллинг ходит по нему.
    'telegram_zapisi' => [
        // H4519: детект анонсов отмены обычными словами → кнопка-подтверждение.
        // Default false: включается на проде после live-smoke (Sandbox-чат).
        'announce_cancel_detect' => (bool) env('TELEGRAM_ZAPISI_ANNOUNCE_CANCEL_DETECT', false),
        // Разовый перенос занятия обычными словами. Оба гейта fail-closed:
        // флаг OFF и пустой список групп означают полную инертность.
        'announce_reschedule_detect' => (bool) env('TELEGRAM_ZAPISI_ANNOUNCE_RESCHEDULE_DETECT', false),
        'announce_reschedule_group_ids' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('TELEGRAM_ZAPISI_ANNOUNCE_RESCHEDULE_GROUP_IDS', '')),
        ))),
        // Подтверждение расписания преподавателем (пилот, MG 01-12-2026): до
        // подтверждения пост расписания уходит в личку преподавателя, а не в
        // группу. Оба гейта fail-closed: флаг OFF и пустой список групп —
        // полная инертность (пост идёт в группу по-старому).
        'schedule_confirm_enabled' => (bool) env('TELEGRAM_ZAPISI_SCHEDULE_CONFIRM_ENABLED', false),
        'schedule_confirm_group_ids' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('TELEGRAM_ZAPISI_SCHEDULE_CONFIRM_GROUP_IDS', '')),
        ))),
        // H8527: студент не молчит — canned-подсказка на reply-вопрос к посту
        // бота + стопочка предложений. Default TRUE по рулингу MG 21-11
        // («молчание бота в учебном чате НЕ допускается никогда»); OFF —
        // только аварийный стоп, не этап раскатки.
        'student_question_ack_detect' => (bool) env('TELEGRAM_ZAPISI_STUDENT_QUESTION_ACK_DETECT', true),
        // H8527: пустой список = ВСЕ zapisi-группы (сознательно НЕ fail-closed,
        // в отличие от соседей: подсказка ничего не мутирует, а её отсутствие
        // и есть инцидент); непустой — allowlist для точечного раскатывания.
        'student_question_group_ids' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('TELEGRAM_ZAPISI_STUDENT_QUESTION_GROUP_IDS', '')),
        ))),
        // H8527: CuratorAi-черновик куратору на каждый вопрос стопочки.
        // LLM живёт только в черновике (P1), в учебный чат не ходит.
        'student_question_ai_draft' => (bool) env('TELEGRAM_ZAPISI_STUDENT_QUESTION_AI_DRAFT', true),
        // Рубильник АВАРИЙНОГО поллинга. Штатно апдейты приходят вебхуком через
        // входной узел; поллинг нужен, только когда узел недоступен. Дефолт
        // false осознанно: команда снимает вебхук, и случайный запуск иначе
        // молча уводил бы бота с рабочей дорожки.
        'poll_enabled' => (bool) env('TELEGRAM_ZAPISI_POLL_ENABLED', false),
        // Сколько Telegram держит соединение, ожидая новых апдейтов. Клиентский
        // таймаут строится от этого значения (+запас) внутри канала.
        'poll_timeout_seconds' => (int) env('TELEGRAM_ZAPISI_POLL_TIMEOUT_SECONDS', 50),
        // Плановый выход демона, после которого supervisor поднимает свежий
        // процесс — иначе после деплоя поллер остаётся на старом коде.
        'poll_max_lifetime_seconds' => (int) env('TELEGRAM_ZAPISI_POLL_MAX_LIFETIME_SECONDS', 3600),
        // Пауза после ошибки getUpdates, чтобы не молотить впустую при
        // недоступности Telegram (туннель упал, сеть моргнула).
        'poll_retry_seconds' => (int) env('TELEGRAM_ZAPISI_POLL_RETRY_SECONDS', 10),
    ],

    // Аварийный long polling кабинетного (студенческого) бота (telegram:poll-student),
    // зеркало telegram_zapisi: штатная дорожка — вебхук; поллинг включается только
    // когда входной узел вебхуков недоступен (инцидент 06-09-2026, «Connection
    // timed out» от подсетей Telegram с ~21-08). Дефолт false — случайный запуск
    // не уводит бота с вебхука молча.
    'telegram_student' => [
        'poll_enabled' => (bool) env('TELEGRAM_STUDENT_POLL_ENABLED', false),
        'poll_timeout_seconds' => (int) env('TELEGRAM_STUDENT_POLL_TIMEOUT_SECONDS', 50),
        'poll_retry_seconds' => (int) env('TELEGRAM_STUDENT_POLL_RETRY_SECONDS', 10),
        'poll_max_lifetime_seconds' => (int) env('TELEGRAM_STUDENT_POLL_MAX_LIFETIME_SECONDS', 3600),
        // Куда реинжектировать апдейты. Пусто → app.url. На текущем про́де app.url
        // указывает на входной узел (мёртвый туннель), поэтому здесь задаётся
        // явно: https://samskrte.ru (инцидент 06-09-2026).
        'reinject_url' => env('TELEGRAM_STUDENT_POLL_REINJECT_URL', ''),
    ],

    /*
     | H5065 — полоса Telegram Business: бот, подключённый к аккаунту владельца,
     | отвечает студенту ОТ ИМЕНИ этого аккаунта (sendMessage с
     | business_connection_id). Токен — СВОЙ, не token поддержки: подключить к
     | Business можно любой бот, и смешивать его с userbot-сессией нельзя.
     |
     | Пустой токен/секрет = полоса выключена (fail-closed 403 на вебхуке), а не
     | «проверку пропускаем» — тот же контракт, что у zapisi/magnet вебхуков.
     */
    'telegram_business' => [
        'token' => env('TELEGRAM_BUSINESS_BOT_TOKEN', ''),
        'secret' => env('TELEGRAM_BUSINESS_WEBHOOK_SECRET', ''),
        // Set when this is the same bot as the student cabinet bot. Telegram
        // permits one webhook per bot, so Business events then share the
        // existing /api/telegram/webhook endpoint and its secret.
        'shared_student_webhook' => (bool) env('TELEGRAM_BUSINESS_SHARED_STUDENT_WEBHOOK', false),
        // Имя аккаунта поддержки, под которым живёт полоса в support-таблицах.
        // Отдельное имя — чтобы ответы Business никогда не смешались с личкой
        // userbot-аккаунта rusamskrtam в аналитике и в дренаже ответов.
        'account_name' => env('TELEGRAM_BUSINESS_ACCOUNT_NAME', 'telegram-business'),
        // Имя бота для логов/диагностики (не секрет).
        'username' => env('TELEGRAM_BUSINESS_BOT_USERNAME', ''),
        // Сколько ждущих ответов досылать за один прогон дренажа.
        'pending_delivery_batch' => (int) env('TELEGRAM_BUSINESS_PENDING_BATCH', 20),
        // Попыток досыла, после которых сообщение помечается «не доставлено» и
        // ждёт человека (тот же контракт, что у MadelineProto-дренажа).
        'pending_delivery_max_attempts' => (int) env('TELEGRAM_BUSINESS_PENDING_MAX_ATTEMPTS', 3),
        // Куда передавать ответы, которые бизнес-полоса не доставит из-за окна
        // (BUSINESS_PEER_USAGE_MISSING — «студент давно не писал»): имя
        // TelegramSupportAccount с ТЕМ ЖЕ файлом сессии, то есть той же персоной
        // Telegram и тем же диалогом студента. Передача в такой аккаунт — досыл
        // по MTProto от того же имени, без окна. Пусто или чужая сессия —
        // фолбэк выключен, ответ помечается «ответьте вручную».
        'window_fallback_account' => env('TELEGRAM_BUSINESS_WINDOW_FALLBACK_ACCOUNT', 'support'),
        'timeout_seconds' => (int) env('TELEGRAM_BUSINESS_TIMEOUT_SECONDS', 15),
        // Автопубликация Story: новые видео из обоих редакционных каналов.
        // Имена @username допустимы до тех пор, пока Bot API присылает их в
        // channel_post; для production надёжнее указать numeric chat id.
        'story_sources' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'TELEGRAM_BUSINESS_STORY_SOURCES', '@samskrte,@samskrtamru',
        ))))),
        'story_active_period' => (int) env('TELEGRAM_BUSINESS_STORY_ACTIVE_PERIOD', 86400),
        'story_caption' => env('TELEGRAM_BUSINESS_STORY_CAPTION', ''),
        'story_daily_video_cap' => (int) env('TELEGRAM_BUSINESS_STORY_DAILY_VIDEO_CAP', 5),
        'story_ffmpeg_binary' => env('TELEGRAM_BUSINESS_STORY_FFMPEG_BINARY', 'ffmpeg'),
        // ASR runs on Ivan/Air; only the already-required final Story transcode runs here.
        'story_subtitles_enabled' => (bool) env('TELEGRAM_BUSINESS_STORY_SUBTITLES_ENABLED', true),
    ],

    'vk' => [
        'bot_token' => env('VK_BOT_TOKEN'),
        'group_id' => env('VK_GROUP_ID'),
        'confirm_code' => env('VK_CONFIRM_CODE'),
        // Секрет VK callback (/api/vk-webhook). Пусто → проверка отключена
        // (см. App\Http\Middleware\VerifyVkBotWebhook).
        'callback_secret' => env('VK_CALLBACK_SECRET'),
    ],

    // H3311: раньше этот блок и Socialite-блок ниже оба назывались 'yandex';
    // PHP last-wins молча выбрасывал api_key/folder_id/agent_id. Читатели
    // речи/агента теперь обязаны ходить в services.yandex_speech.
    'yandex_speech' => [
        'api_key' => env('YANDEX_API_KEY'),
        'folder_id' => env('YANDEX_FOLDER_ID'),
        'agent_id' => env('YANDEX_AGENT_ID'),
    ],

    // SMS.ru — резервный канал для «спящих» студентов без Telegram/VK/рабочего
    // email (students:send-login-invites). Пусто → SMS-канал отключен (см.
    // App\Services\Messaging\SmsRuChannel::isConfigured()).
    'sms_ru' => [
        'api_id' => env('SMS_RU_API_ID'),
    ],

    // «Мозги» ИИ-куратора TG/VK. Любой OpenAI-совместимый шлюз; по умолчанию —
    // OpenRouter с DeepSeek V3 (быстро/дёшево, контекст ~64k). При блокировке
    // OpenRouter по IP переключаемся на прямой DeepSeek:
    // OPENROUTER_BASE_URL=https://api.deepseek.com, OPENROUTER_MODEL=deepseek-chat
    // (без префикса «deepseek/»), ключ — с platform.deepseek.com.
    // См. App\Services\Bot\CuratorAi.
    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        'model' => env('OPENROUTER_MODEL', 'deepseek/deepseek-v4-flash'),
        // $ per 1M tokens, per OpenRouter model — source: openrouter.ai/<model>,
        // checked 12-07-2026 (H763). Unknown models fall back to null spend
        // rather than guessing a price (SupportObservability::llm()).
        'pricing' => [
            'deepseek/deepseek-chat' => [
                'prompt_per_1m' => (float) env('OPENROUTER_PRICE_DEEPSEEK_CHAT_PROMPT', 0.2002),
                'completion_per_1m' => (float) env('OPENROUTER_PRICE_DEEPSEEK_CHAT_COMPLETION', 0.8001),
            ],
        ],
    ],

    // H3312: единый канонический адрес суперадмина - только из env, без
    // литерального фолбэка (литерал в публичном репо = раскрытие логина
    // super_admin). Fail-closed: пустой ADMIN_EMAIL отключает админ-функции
    // (Horizon deny, backup-уведомления skip, админ-письма по платежам skip),
    // а не уводит их на «угаданный» адрес. Прод получает значение через
    // DEPLOY_QUEUE (Uprava); DatabaseSeeder дополнительно требует
    // непустой ADMIN_PASSWORD перед сидированием.
    'admin' => [
        'email' => env('ADMIN_EMAIL', ''),
        'password' => env('ADMIN_PASSWORD'),
    ],

    // Smoke-менеджер для проверки входа / CRM (не super_admin).
    // php artisan users:ensure-test-manager — идемпотентно, пароль только из .env.
    'test_manager' => [
        'email' => env('TEST_MANAGER_EMAIL', 'smoke-manager@samskrte.ru'),
        'password' => env('TEST_MANAGER_PASSWORD'),
        'name' => env('TEST_MANAGER_NAME', 'Smoke Manager'),
    ],

    // Smoke-студент для cabinet:probe student-ветки (role=null).
    // php artisan users:ensure-test-student
    'test_student' => [
        'email' => env('TEST_STUDENT_EMAIL', 'smoke-student@samskrte.ru'),
        'password' => env('TEST_STUDENT_PASSWORD'),
        'name' => env('TEST_STUDENT_NAME', 'Smoke Student'),
    ],

    'lecture_builder' => [
        'url' => env('LECTURE_BUILDER_URL', 'http://127.0.0.1:5001'),
        'token' => env('LECTURE_BUILDER_TOKEN'),
        'timeout' => (int) env('LECTURE_BUILDER_TIMEOUT', 180),
        // AI-задачи могут идти долго (особенно correct: N запросов подряд)
        'ai_timeout' => (int) env('LECTURE_BUILDER_AI_TIMEOUT', 600),
    ],

    // === ВЕБИНАРЫ ZOOM (Server-to-Server OAuth, issue #78) ===
    // Все три значения создаёт владелец в Zoom Marketplace (S2S OAuth app);
    // в коде секретов нет. Кнопка «Создать Zoom-встречу» в ScheduleResource
    // показывается, только когда все три заданы (ZoomService::isConfigured()).
    'zoom' => [
        'account_id' => env('ZOOM_ACCOUNT_ID'),
        'client_id' => env('ZOOM_CLIENT_ID'),
        'client_secret' => env('ZOOM_CLIENT_SECRET'),
        'timeout' => (int) env('ZOOM_TIMEOUT', 30),
        // Secret Token из настроек Event Subscriptions приложения. Подписывает
        // вебхуки и проверку URL. Обязателен: пустой → endpoint 503.
        'webhook_secret' => env('ZOOM_WEBHOOK_SECRET'),
        // Доп. аккаунты Zoom школы: посещаемость забирается и с них (школа ведёт
        // основной аккаунт + дополнительные, комнаты курсов живут в разных).
        // На каждый аккаунт выпускается своё S2S OAuth-приложение (войти в
        // Marketplace под логином этого аккаунта → Build App → Server-to-Server
        // OAuth). Слот zoom2 заполняется переменными ZOOM2_ACCOUNT_ID /
        // ZOOM2_CLIENT_ID / ZOOM2_CLIENT_SECRET; ZOOM2_WEBHOOK_SECRET — свой
        // Secret Token Event Subscriptions этого приложения (эндпоинт тот же).
        'extra_accounts' => array_filter([
            'zoom2' => array_filter([
                'account_id' => env('ZOOM2_ACCOUNT_ID'),
                'client_id' => env('ZOOM2_CLIENT_ID'),
                'client_secret' => env('ZOOM2_CLIENT_SECRET'),
                'webhook_secret' => env('ZOOM2_WEBHOOK_SECRET'),
            ]),
        ]),
    ],

    // === СОЦИАЛЬНАЯ АВТОРИЗАЦИЯ (Socialite) ===
    // Кнопка провайдера показывается, только если задан его client_id (см.
    // App\Services\SocialAuthService::enabledProviders). Секреты — в .env.
    // VK и Yandex требуют community-драйверов socialiteproviders/*.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],
    'vkontakte' => [
        'client_id' => env('VK_CLIENT_ID'),
        'client_secret' => env('VK_CLIENT_SECRET'),
        'redirect' => env('VK_REDIRECT_URI', '/auth/vkontakte/callback'),
    ],
    'yandex' => [
        'client_id' => env('YANDEX_CLIENT_ID'),
        'client_secret' => env('YANDEX_CLIENT_SECRET'),
        'redirect' => env('YANDEX_REDIRECT_URI', '/auth/yandex/callback'),
    ],

    // === ОПЛАТА ИЗ-ЗА РУБЕЖА (PayPal, полу-интегрированная, H2017) ===
    // Автосписания нет: студент платит на me_link и подаёт заявку
    // (PaypalClaimController: from + date + amount), админ сверяет вручную.
    // Prod 31-07-2026: enabled=true, recipient gasyoun@gmail.com.
    // false → /paypal/* 404, CTA скрыта.
    'paypal' => [
        'enabled' => (bool) env('PAYPAL_CLAIM_ENABLED', false),
        'me_link' => env('PAYPAL_ME_LINK'),      // напр. https://www.paypal.com/paypalme/xxx
        'recipient' => env('PAYPAL_RECIPIENT'),  // email/имя получателя для инструкции студенту
        // Ruling 22-08-2026: заявка СУЩЕСТВУЮЩЕГО ученика (вошедшего в кабинет)
        // сразу становится paid — доступ/финансы открываются немедленно, сверка
        // выборочная и пост-фактум (фильтр «PayPal: без сверки»). Гости с новым
        // email идут по-старому через pending → ручную сверку.
        // false → откат к ручной сверке для всех, без деплоя логики.
        'trust_existing_students' => (bool) env('PAYPAL_TRUST_EXISTING_STUDENTS', true),
        // H5083 (ремедиация H5046): auto-trust требует не только сессии, но и
        // «дозагрузочного» аккаунта — возраст ≥ N часов ИЛИ хотя бы один
        // PAID-платеж (см. App\Services\Payments\ClaimTrustPolicy). Иначе
        // сессия, сама mintившая аккаунт первым POST'ом, доверяла бы себе на
        // втором POST'е (auto-paid без сверки).
        // H6395 lever 2: 168 ч = 7 сут = легаси CLAIM_TRUST_MIN_AGE_DAYS, чтобы
        // включение features.claim_trust_policy без env-тюнинга не меняло поведение.
        'trust_min_account_age_hours' => (int) env('PAYPAL_TRUST_MIN_ACCOUNT_AGE_HOURS', 168),
        // MG 23-08-2026: в PayPal платят только EUR (предпочтительно) и USD,
        // и дороже рублевых — рублевую цену тарифа на форме НЕ показываем.
        // Валютная цена за БЛОК по course_id; показывается только блочным
        // тарифам. Источник прайса: Google-таблица цен (гр.53 Кочергиной =
        // тот же блок 8000 ₽ = 105 $/90 €).
        'foreign_block_prices' => [
            434 => ['eur' => 90, 'usd' => 105], // Грамматика по Кочергиной
        ],
        // H3819/H3821: доля наценки над чистой конвертацией RUB→EUR/USD в
        // published fixed price list (см. PaypalForeignPriceService), покрывающая
        // комиссию PayPal (§4 PAYPAL_RECONCILIATION_MONEY_CONTOUR) и снос курса
        // между расчётом и оплатой. Не применяется к student_discounts-активным
        // местам — рулинг MG про carve-out.
        'fixed_price_markup' => (float) env('PAYPAL_FIXED_PRICE_MARKUP', 0.08),
        // H2027 PayPal Subscriptions API (auto-bill diaspora) — separate from claim.
        // Master flag default OFF; secrets never committed. See
        // docs/ARCHITECTURE_PAYPAL_SUBSCRIPTIONS_2026.md
        'subscriptions' => [
            'enabled' => (bool) env('PAYPAL_SUBSCRIPTIONS_ENABLED', false),
            'mode' => env('PAYPAL_API_MODE', 'sandbox'), // sandbox|live
            'client_id' => env('PAYPAL_CLIENT_ID'),
            'client_secret' => env('PAYPAL_CLIENT_SECRET'),
            'webhook_id' => env('PAYPAL_WEBHOOK_ID'),
            // Test-only escape hatch — never true in prod .env
            'skip_signature_verify' => (bool) env('PAYPAL_SKIP_WEBHOOK_SIGNATURE', false),
            'base_url' => env('PAYPAL_API_BASE_URL'), // optional override
        ],
    ],

    // H3497 — заявка об оплате банковским переводом (SEPA/SWIFT на внешний счёт
    // получателя школы за рубежом). Флаг default OFF: маршрут отвечает 404, пока
    // MG не скажет включать. Реквизиты получателя — только из env, не хардкод.
    'bank_claim' => [
        'enabled' => (bool) env('BANK_CLAIM_ENABLED', false),
        // Заявка вошедшего существующего ученика сразу paid (зеркало рулинга
        // 22-08-2026 из PayPal-канала); гость с новым email → ручная сверка.
        'trust_existing_students' => (bool) env('BANK_TRUST_EXISTING_STUDENTS', true),
        // H5083: зеркало PayPal-канала — auto-trust требует дозагрузочный
        // аккаунт (возраст ≥ N часов ИЛИ один PAID-платеж). ClaimTrustPolicy.
        // H6395 lever 2: дефолт = легаси-окно 7 сут (см. paypal-канал).
        'trust_min_account_age_hours' => (int) env('BANK_TRUST_MIN_ACCOUNT_AGE_HOURS', 168),
        // Реквизиты для шага 1 формы (показываются ученику).
        'recipient_name' => env('BANK_RECIPIENT_NAME', ''),
        'iban' => env('BANK_RECIPIENT_IBAN', ''),
        'bic' => env('BANK_RECIPIENT_BIC', ''),
        'bank_name' => env('BANK_RECIPIENT_BANK_NAME', ''),
    ],

    // H4627 — заявка «я заплатил преподавателю напрямую» (как PayPal-pending).
    // Флаг default OFF (деньги на личный счёт — деньги-контур): включается
    // TEACHER_PAY_ENABLED=1 на проде. Авто-доверия нет — каждую заявку сверяет
    // куратор по выписке преподавателя.
    'teacher_pay' => [
        'enabled' => (bool) env('TEACHER_PAY_ENABLED', false),
    ],

    // H6198 — уведомление «перевёл рублями лично Гасунсу» (мимо Точки).
    // Флаг default OFF (money-контур): включается GASUNS_PAY_ENABLED=1 на
    // проде. Авто-доверия нет — каждую заявку сверяет человек (получатель
    // перевода подтверждает поступление лично).
    'gasuns_pay' => [
        'enabled' => (bool) env('GASUNS_PAY_ENABLED', false),
        // Рулинг MG 06-10 «по умолчанию сверка сразу проходит»: устоявшийся
        // ученик — сразу paid (зеркало paypal.trust_existing_students).
        // Kill-switch на случай волны спама/ошибок — false → все заявки pending.
        'trust_existing_students' => (bool) env('GASUNS_PAY_TRUST_EXISTING', true),
        // H6395 lever 2: порог канала для features.claim_trust_policy=ON
        // (168 ч = 7 сут — как у легаси-предиката).
        'trust_min_account_age_hours' => (int) env('GASUNS_PAY_TRUST_MIN_ACCOUNT_AGE_HOURS', 168),
    ],

    // H4462 — аудит-след перезаписи паролей (инцидент 09-09-2026: smoke-студент
    // id=6857 перезаписан молча). Лог пишется в именованный канал из logging.php
    // (по умолчанию 'stack'); логируется факт перезаписи, writer и ip/session —
    // никогда сам пароль или его хеш.
    'password_audit' => [
        'channel' => env('PASSWORD_AUDIT_LOG_CHANNEL', 'stack'),
    ],

    // H8761 — reverse-proxy upstream для «Пахтания океана» (SamudraManthanam/web)
    // под гейтом ClubEntitlement::allows($user, 'additive_samudra') (Top).
    'samudra' => [
        'url' => env('SAMUDRA_INTERNAL_URL', 'http://127.0.0.1:8000'),
        'proxy_secret' => env('SAMUDRA_PROXY_SECRET', ''),
        'timeout' => (int) env('SAMUDRA_PROXY_TIMEOUT', 15),
    ],

];
