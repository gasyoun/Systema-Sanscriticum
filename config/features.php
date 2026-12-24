<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Фича-флаги
    |--------------------------------------------------------------------------
    */

    /*
     | Зачёт уже оплаченных блоков/половин в стоимость ПОЛНОГО курса (тариф full).
     | Сейчас ВЫКЛЮЧЕН: при покупке «весь курс» ранее купленные блоки НЕ вычитаются
     | из цены (показываем только обычную скидку). Включить, когда созреем —
     | true здесь или FULL_COURSE_BLOCK_CREDIT=true в .env.
     |
     | Внимание: зачёт «половина блока → целый блок» работает ВСЕГДА и этим
     | флагом не управляется (см. Tariff::upgradeCreditForUser).
     */
    'full_course_block_credit' => (bool) env('FULL_COURSE_BLOCK_CREDIT', false),

    /*
     | H5001 — пробное занятие: доступ только к уроку, где он реально есть.
     | ВЫКЛЮЧЕН по умолчанию (поведение как прежде). Когда включён:
     |  - цель гранта для ПРОШЕДШЕГО занятия — урок этой даты с записью
     |    (video/rutube/youtube), а не пустая заготовка (дефект B);
     |  - если цели нет (trial_lesson_id пуст или записи ещё нет), грант не
     |    создаётся, письмо/телеграм «запись открыта» НЕ уходят покупателю,
     |    админам уходит громкий алерт в Telegram (дефект A).
     | Включить: TRIAL_GRANT_HARDENING=true в .env + php artisan config:cache.
     */
    'trial_grant_hardening' => (bool) env('TRIAL_GRANT_HARDENING', false),

    /*
     | Пробное занятие переключается само (08-10-2026). Раньше после занятия пин
     | (trial_schedule_id) «протухал»: кнопка продавала запись прошедшего, пока
     | человек не переуказывал занятие в Filament по алерту trial:check-freshness.
     | trial:auto-advance (каждые 15 мин): занятие пина началось → следующее
     | занятие того же курса и той же группы; урок-заготовку создаёт прежний
     | Course::syncTrialPlaceholderLesson(). Следующего нет — ничего не трогает.
     | Уже купившие сохраняют доступ к своему уроку. Платёжный путь не меняется.
     |
     | ВЫКЛ по умолчанию (денежный контур). Включение — TRIAL_AUTO_ADVANCE=true
     | + config:cache; проверка — php artisan trial:auto-advance --dry-run.
     */
    'trial_auto_advance' => (bool) env('TRIAL_AUTO_ADVANCE', false),

    /*
     | Единый ответ из Helpdesk с маршрутизацией в канал разговора. ВЫКЛЮЧЕН по
     | умолчанию: когда включён, ответ куратора на диалог, живущий в
     | импортированном TG-support (userbot), пишется в TelegramSupportMessage
     | (исходящее) и привязывается к треду, а не в веб-ChatMessage. Реальная
     | доставка через userbot пока НЕ подключена — запись помечается pending и
     | логируется. Веб/бот-каналы работают как прежде. Включать осознанно.
     */
    'support_unified_reply' => (bool) env('SUPPORT_UNIFIED_REPLY', false),

    /*
     | ИИ-ассист в поддержке: черновик ответа (suggested-reply) и краткое
     | резюме диалога поверх существующего SupportAiReplyEvent/ai_state.
     | ВЫКЛЮЧЕН по умолчанию — не шлёт ничего сам, только готовит черновик
     | куратору. Требует OPENROUTER_API_KEY.
     */
    'support_ai_assist' => (bool) env('SUPPORT_AI_ASSIST', false),

    /*
     | Включать ли содержимое ИМПОРТИРОВАННОГО Telegram-support (приватные ЛС) в
     | контекст, уходящий во внешний LLM (OpenRouter) при support_ai_assist.
     | ВЫКЛЮЧЕН по умолчанию: приватные TG-сообщения НЕ покидают систему — ИИ-ассист
     | работает только по веб-чату, пока это явно не разрешено. Включать осознанно
     | (согласие/приватность), см. docs/support-subsystem-map.md.
     */
    'support_ai_include_telegram' => (bool) env('SUPPORT_AI_INCLUDE_TELEGRAM', false),

    /*
     | Дефолтный дневной предел LLM-черновиков FAQ-суггестера v2 (S5, категории
     | D/E/F — цена/доступ/материалы). Ограничивает расход на OpenRouter, если в
     | админке (MarketingSetting.support_ai_daily_cap) значение не задано (NULL).
     | 0 → без предела. Считается по событиям SupportAiReplyEvent.answer_llm_drafted
     | за сутки.
     */
    'support_ai_daily_cap' => (int) env('SUPPORT_AI_DAILY_CAP', 100),

    /*
     | Авто-напоминания CRM: демоны, которые сами ПИШУТ людям по воронке
     | (напоминание менеджеру о лидах с наступившим next_contact_at — команда
     | leads:remind-followup). ВЫКЛЮЧЕН по умолчанию — чтобы отладить каденс и
     | текст прежде, чем система начнёт слать сообщения. Включать осознанно:
     | CRM_REMINDERS=true в .env. Пассивные уведомления (аудит, digest куратору
     | о просрочках) этим флагом НЕ управляются — только исходящие людям пинги.
     */
    'crm_reminders' => (bool) env('CRM_REMINDERS', false),

    /*
     | Операторский «кокпит» CRM (H221): страница «Моя работа сегодня»
     | (лиды на контакт, просроченные обещания, риск оттока, поддержка без
     | ответа), общая библиотека шаблонов (MessageTemplate), действие
     | «Отправить шаблон» в реактивации и полный механизм назначения
     | ответственного в поддержке (селектор в шапке Helpdesk, дополняет
     | «Взять диалог» из H230). ВЫКЛЮЧЕН по умолчанию: пилот для роли `manager`
     | (нетех-ассистент). Пока флаг OFF — интерфейс не меняется.
     */
    'crm_cockpit' => (bool) env('CRM_COCKPIT', false),

    /*
     | CRM Wave 1 (H2483): Filament «Карточка 360» — единая лента Lead/Deal/
     | FollowUpTask/Payment/support/ActivityEvent без зеркала фактов.
     | ВЫКЛ по умолчанию. Деньги и доступ только читаются. Включение —
     | CRM_CUSTOMER_360=true + config:cache после ревью.
     */
    'crm_customer_360' => (bool) env('CRM_CUSTOMER_360', false),

    /*
     | CRM Wave 2 (H2484): lifecycle-правила готовят черновики Campaign /
     | FollowUpTask по незавершённому чекауту, отсутствию первого действия
     | в кабинете и следующему курсу. ВЫКЛ по умолчанию. Dry-run работает
     | и при OFF; --apply и Filament-страница — только при ON. Отправка
     | писем по-прежнему только через человеческое «Отправить» и флаг
     | email_campaigns. Включение — CRM_LIFECYCLE_AUTOMATION=true.
     */
    'crm_lifecycle_automation' => (bool) env('CRM_LIFECYCLE_AUTOMATION', false),

    /*
     | CRM Wave 3 (H2485): pipeline-weighted sales forecast + manager dashboard.
     | ВЫКЛ по умолчанию. Сервис и `crm:forecast-report` читают Deal/Payment
     | и ничего не пишут; Filament `/admin/sales-forecast` виден только при ON.
     | Вероятности/окна — config/crm_forecast.php, не в Blade.
     | Включение — CRM_SALES_FORECAST=true + config:clear.
     */
    'crm_sales_forecast' => (bool) env('CRM_SALES_FORECAST', false),

    /*
     | Авто-постинг ссылки на занятие в Telegram-чат группы за N минут до старта
     | (команда classes:post-group-link, P0 автоматизации «Отдела заботы»).
     | ВЫКЛЮЧЕН по умолчанию: включается флагом class_link_autopost_enabled в
     | админке (MarketingSetting). Этот env-флаг — аварийный рубильник на уровне
     | деплоя. Требует, чтобы у группы был заполнен telegram_chat_id.
     */
    'class_link_autopost' => (bool) env('CLASS_LINK_AUTOPOST', false),

    /*
     | Автоопрос о присутствии: перед занятием @zapisi_ORSbot вешает в Telegram-чат
     | группы опрос «Будете?» (Буду / Опоздаю / Не смогу), команда
     | classes:post-attendance-poll. ВЫКЛЮЧЕН по умолчанию. Требует
     | telegram_zapisi_bot и telegram_chat_id у группы. Голоса учеников с
     | привязанным Telegram пишутся в предупреждения о занятии, если включён
     | attendance_notices.
     |  - attendance_poll_lead_minutes — за сколько минут до старта вешать опрос;
     |  - attendance_poll_group_ids — id пилотных групп через запятую; пусто —
     |    все группы с привязанным чатом.
     */
    'attendance_poll_autopost' => (bool) env('ATTENDANCE_POLL_AUTOPOST', false),
    'attendance_poll_lead_minutes' => (int) env('ATTENDANCE_POLL_LEAD_MINUTES', 1440),
    'attendance_poll_group_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('ATTENDANCE_POLL_GROUP_IDS', '')),
    ))),

    /*
     | Итоги автоопроса о присутствии: classes:close-attendance-polls закрывает
     | опрос за attendance_poll_report_lead_minutes минут до старта и шлёт итоги
     | админам в личку (ADMIN_TELEGRAM_ID). Если «буду» меньше
     | attendance_poll_cancel_threshold — к итогам добавляется кнопка «Отменить
     | занятие» (каскад +7 дней, ScheduleMover::cancelAndShiftWeek).
     |  - attendance_poll_report_admins — рубильник: false = и не закрывать авто,
     |    и не слать итоги (по умолчанию включён);
     |  - attendance_poll_report_lead_minutes — за сколько минут до старта
     |    закрывать и слать итоги (по умолчанию 60 — за час до занятия). Держите
     |    МЕНЬШЕ attendance_poll_lead_minutes, чтобы голоса успели накопиться
     |    (опрос вешается за attendance_poll_lead_minutes, итоги — за report_lead);
     |  - attendance_poll_cancel_threshold — минимум «буду», ниже которого
     |    предлагается кнопка отмены.
     */
    'attendance_poll_report_admins' => (bool) env('ATTENDANCE_POLL_REPORT_ADMINS', true),
    'attendance_poll_report_lead_minutes' => (int) env('ATTENDANCE_POLL_REPORT_LEAD_MINUTES', 60),
    'attendance_poll_cancel_threshold' => (int) env('ATTENDANCE_POLL_CANCEL_THRESHOLD', 5),

    /*
     | FAQ-суггестер «Отдела заботы» (H247, тикет S3): факт-черновик ответа на
     | фактологические вопросы категорий A (Zoom/ссылка), B (записи), C (расписание)
     | из данных LMS — БЕЗ единого LLM-вызова. Бот сам НЕ отвечает студенту: готовит
     | pending-черновик, куратор в Helpdesk жмёт Принять/Изменить/Отклонить.
     | ВЫКЛ по умолчанию: это deploy-рубильник. Реальный запуск требует ещё и
     | админ-тумблера support_answer_suggester_enabled (MarketingSetting).
     */
    'support_answer_suggester' => (bool) env('SUPPORT_ANSWER_SUGGESTER', false),

    /*
     | Эмбед веб-чата для samskrtam.ru (H5451): публичный GET /chat/embed —
     | standalone-страница с одним support-chat-widget без лейаута кабинета,
     | которую магазин встраивает в iframe (кнопка «Спросить» на WP-стороне).
     | Selfgate: OFF → 404. CSP frame-ancestors ограничен samskrtam.ru и
     | выставляется ТОЛЬКО на этом ответе. Троттлинг как у chat/message.
     | Включение: SUPPORT_CHAT_EMBED=true + php artisan config:cache.
     */
    'support_chat_embed' => (bool) env('SUPPORT_CHAT_EMBED', false),

    /*
     | Шаблонные черновики FAQ-суггестера ПЕРЕД LLM (H1838, тикет S9). Когда ВКЛ,
     | категория D/E/F с привязанным шаблоном (MessageTemplate.suggester_category)
     | получает черновик из шаблона с подстановкой плейсхолдеров — LLM для неё
     | не вызывается вовсе (дешевле и консистентнее); непривязанные категории
     | идут прежним LLM-путём (support_ai_assist) без изменений. ВЫКЛ по
     | умолчанию — deploy-рубильник: пока флаг OFF, суггестер ведёт себя
     | байт-в-байт как до H1838, даже если привязки уже расставлены в админке.
     | Включение — SUPPORT_TEMPLATE_DRAFTS=true + config:cache после ревью.
     */
    // H7591: суггестер-полоса (черновик-подсказка куратору по шаблону) — on.
    'support_template_drafts' => (bool) env('SUPPORT_TEMPLATE_DRAFTS', true),

    /*
     | FAQ RAG for Helpdesk suggester (H2448 Track B): BM25 top-3 chunks from
     | resources/knowledge/faq.md with citations before template/LLM.
     | ВЫКЛ по умолчанию. Requires support_answer_suggester (deploy + admin
     | toggle) to produce suggestions at all; this flag only adds retrieval.
     | Money/policy (category D): refuse draft if best BM25 score < threshold
     | (config support.faq_rag.min_score). Never auto-sends to student.
     | Enable: FAQ_RAG_SUGGESTER=true + config:cache after review. Flag OFF on prod.
     */
    'faq_rag_suggester' => (bool) env('FAQ_RAG_SUGGESTER', false),

    /*
     | H4001 (Wave 3 leverage-плана): dense-нога ретривала — reciprocal rank
     | fusion BM25 ∪ knowledge_chunks поверх bge-m3 с GPU-узла за туннелем.
     | ВЫКЛ по умолчанию: при OFF HybridRetriever байт-в-байт отдаёт ranking
     | BM25 (dense-нога даже не зовётся — туннель не в request-path), и ни
     | один потребитель lane'а не переключён. Включение — решение человека
     | после чтения eval-таблицы H4001 (гибрид ≥ BM25 на обоих наборах).
     | Enable: FAQ_HYBRID_RETRIEVAL=true + config:cache.
     */
    'faq_hybrid_retrieval' => (bool) env('FAQ_HYBRID_RETRIEVAL', false),

    /*
     | H3234 (issue #1633 этап 5): теневая генерация. OpenRouter по-прежнему
     | отвечает студенту; рядом Horizon-job (OllamaShadowReplyJob) прогоняет
     | ТОТ ЖЕ промпт через локальный qwen3:14b (туннель → 127.0.0.1:11434,
     | knowledge.generation_model) и пишет ответ в SupportAiReplyEvent
     | (event_type=ollama_shadow) рядом с онлайн-логом — неделя живого
     | сравнения до флипа этапа 6. Узел умер → событие status=error, студенту
     | ничего не уходит, наружу не откатываемся. Требует bot_faq_retrieval
     | фактического ответа бота, но технически независим от других флагов.
     | ВЫКЛ по умолчанию. Enable: BOT_OLLAMA_SHADOW=true + config:cache.
     */
    'bot_ollama_shadow' => (bool) env('BOT_OLLAMA_SHADOW', false),

    /*
     | H3234 (issue #1633 этап 6): переключение генерации на локальную модель.
     | CuratorAi в этом режиме ходит ТОЛЬКО в 127.0.0.1:11434
     | (knowledge.generation_model) и НИКОГДА не откатывается в OpenRouter/
     | DeepSeek — иначе приватность превращается в «приватность, пока работает
     | туннель» (текст issue). Узел недоступен → reply() = null → контроллеры
     | отвечают детерминированно (StudentSelfService + предложение «позови
     | куратора»), студенту отвечаем без внешнего API.
     | ВЫКЛ по умолчанию; флип — решение человека после shadow-недели (до
     | 01-10-2026). Enable: BOT_LOCAL_GENERATION=true + config:cache.
     */
    'bot_local_generation' => (bool) env('BOT_LOCAL_GENERATION', false),

    /*
     | H3766 B4 (стадия 1 issue #1633, рулинг R5): вместо того чтобы класть в
     | системный промпт ИИ-куратора ВЕСЬ faq.md (~46 000 символов на каждый
     | вопрос), BotKnowledgeBase кладёт top-K разделов, найденных тем же
     | BM25-ретривером H2448, что уже работает в подсказках куратору. Каталог
     | курсов (CourseCatalogProvider::markdown) по-прежнему идёт ЦЕЛИКОМ —
     | цены берутся только оттуда, и ретривал не имеет права их отфильтровать.
     |
     | Когда вопрос неизвестен (systemPrompt() без $userQuestion) или ретривер
     | ничего не нашёл, поведение байт-в-байт прежнее: весь FAQ.
     |
     | ВЫКЛ по умолчанию. Включение — осознанный шаг: BOT_FAQ_RETRIEVAL=true +
     | config:cache после зелёного смоука на реальных вопросах кабинета
     | (docs/RESULTS_BOT_FAQ_RETRIEVAL_SMOKE_*.md).
     */
    'bot_faq_retrieval' => (bool) env('BOT_FAQ_RETRIEVAL', false),

    /*
     | Этап 4 (#1633 / EXPERIMENT_OLLAMA_GPU_OCT1_2026.md) — вопросы студента по
     | расшифровкам ЕГО занятий в кабинетном боте.
     |
     | Контур доступа: выдача ограничена LessonGate::canWatch — тем же гейтом,
     | что и скачивание стенограммы. Генерация ТОЛЬКО локальная (qwen3 на узле
     | через туннель), внешнего фолбэка нет: текст платного занятия не уходит
     | стороннему провайдеру. Цитаты короткие (knowledge.lesson.quote_chars),
     | лекция целиком через бота не выдаётся — H3308.
     |
     | Когда ВЫКЛ: ветка в TelegramWebhookController не срабатывает вовсе,
     | вопросы идут обычному ИИ-куратору, команды /уроки и /урок молчат,
     | knowledge:index-lessons ничего не индексирует. Прод-инертно.
     |
     | Включение — осознанный шаг: LESSON_QA_ENABLED=true + config:cache после
     | прогона knowledge:index-lessons и проверки на своём аккаунте.
     */
    'lesson_qa' => (bool) env('LESSON_QA_ENABLED', false),

    /*
     | ИИ-помощник на странице занятия в кабинете — функции расширения
     | ClassNote, перенесённые на урок: пересказ по стенограмме, вопросы для
     | самопроверки, конспект из заметок студента, «объяснить выделенное»,
     | вопрос по занятию. Вкладка «✦ ИИ» в боковой колонке урока.
     |
     | Контур тот же, что у lesson_qa: доступ — LessonGate::canWatch, генерация
     | ТОЛЬКО локальная (CuratorAi::localChatWithUsage, рулинг #1633) — текст
     | платного занятия и заметки студента стороннему провайдеру не уходят.
     | Генерация живёт в очереди (LessonAiJob), страница опрашивает статус —
     | request-path не держит 1–2 минуты ожидания модели.
     |
     | Когда ВЫКЛ: вкладку видят суперадмин и студенты с отметкой «Тестировщик
     | ИИ» (users.lesson_ai_tester, ставит суперадмин в карточке/списке
     | пользователей) — обкатка на проде на живых стенограммах с полным
     | дневным лимитом; остальным вкладки нет, маршруты /c/{slug}/u/{id}/ai*
     | отвечают 404.
     |
     | Когда ВКЛ — официальный релиз: LESSON_AI_ENABLED=true + config:cache.
     | Вкладка у всех, кто может открыть урок. Полный дневной лимит —
     | подписчикам уровня Club и выше (лестница /klub: 2 000 и 5 000 ₽ в месяц)
     | и суперадмину; остальным — пробные запросы, один раз за аккаунт.
     | Число пробных и условия — config/lesson_ai.php (trial_requests).
     */
    'lesson_ai' => (bool) env('LESSON_AI_ENABLED', false),

    /*
     | H3768 (рулинг MG 31-08-2026 «только F»): ЖИВОЙ автоответ студенту из FAQ.
     |
     | До сих пор BM25-ответ доходил только до куратора (подсказка) или до
     | теневого журнала. Здесь он впервые уходит студенту сам — в категориях
     | support.faq_rag.live_categories (сейчас одна: F, материалы/ДЗ/сертификаты)
     | и только выше покатегорийного порога, выведенного H3766 B5.
     |
     | D (деньги) и E (доступы) исключены В КОДЕ, а не конфигом — рулинг R3.
     |
     | Оговорка, которую нельзя терять: порог F (15.7) выведен на 100-вопросном
     | наборе, где выше него оказались 7 вопросов. Это провизорная калибровка;
     | первая же неделя живого трафика может её опрокинуть, и тогда флаг
     | выключается — BOT/SUPPORT_DM_AUTO_REPLY_LIVE_FAQ=false + config:cache.
     |
     | ВЫКЛ по умолчанию. Ответ всегда несёт ссылку на раздел FAQ (faqDraft).
     */
    'support_dm_auto_reply_live_faq' => (bool) env('SUPPORT_DM_AUTO_REPLY_LIVE_FAQ', false),

    /*
     | H4404 (рулинг MG 08-09-2026 «LLM-черновики»): LLM-ветка автоответа в
     | личке саппорта. В отличие от шаблонной (SUPPORT_AUTO_REPLY_TEMPLATES) и
     | FAQ-ветки (SUPPORT_DM_AUTO_REPLY_LIVE_FAQ) НЕ зависит от классификатора
     | категорий: в пробе H3380 он вернул category=null на 8 из 8 живых
     | dm_hinted — ветка, привязанная к категории, в трафике не стреляла.
     |
     | Студент получает ответ, сформулированный внешним LLM по живому
     | FAQ-контексту, не чаще одного раза в cooldown-окно на серию сообщений.
     | Стоит ПОСЛЕ FAQ-ветки (15.7): если FAQ уверенно отвечает сам, LLM не
     | нужен. R3-запреты из SupportDmAutoReply::llmRefusalReason() остаются в
     | коде: деньги, доступы, спам-слова гонят в отказ-и-эскалацию при любом
     | конфиге.
     |
     | Каждый вызов пишется в журнал (dm_auto_sent kind=llm_draft /
     | dm_llm_refused / dm_llm_shadow_would_send) с версией промпта и моделью.
     |
     | ВЫКЛ по умолчанию; живое включение — решение MG после недели тени.
     */
    'support_dm_llm_drafts' => (bool) env('SUPPORT_DM_LLM_DRAFTS', false),

    /*
     | H4404: ЖИВАЯ отправка LLM-ответов. Пока false, сформулированный ответ
     | пишется в тень (dm_llm_shadow_would_send) и студенту не уходит.
     | Переключается ТОЛЬКО вместе с SUPPORT_DM_LLM_DRAFTS и только решением
     | MG после недели теневого сбора. Откат: false + config:cache.
     */
    'support_dm_llm_drafts_live' => (bool) env('SUPPORT_DM_LLM_DRAFTS_LIVE', false),

    /*
     | H5065: ЧЬЯ модель формулирует ответ студенту в LLM-ветке лички и полосы
     | Telegram Business. true → локальный узел (Ollama, knowledge.base_url):
     | вопрос и справка не покидают школу, стоимость ответа нулевая, внешние
     | рейт-лимиты перестают быть потолком. false (по умолчанию) → внешний
     | провайдер, как было.
     |
     | Узел недоступен → формулировки нет, полоса уходит в шаблон/ack/подсказку
     | куратору. Внешний провайдер в локальном режиме не вызывается НИКОГДА
     | (контракт H3234: откат на внешний = снятие обещания приватности).
     */
    'support_dm_llm_drafts_local' => (bool) env('SUPPORT_DM_LLM_DRAFTS_LOCAL', false),

    /*
     | H3233 B: автоответ простых A/B/C в личке саппорт-аккаунта + подсказка
     | кураторам на сложные. ВЫКЛ по умолчанию = откат на A (кабинетный бот,
     | Helpdesk-черновики, люди печатают в Telegram). Деньги (D) не автоотвечает.
     | Доставка — pending + telegram-support:sync, не Horizon.
     | Включение: SUPPORT_DM_AUTO_REPLY=true + config:cache.
     */
    'support_dm_auto_reply' => (bool) env('SUPPORT_DM_AUTO_REPLY', false),

    /*
     | H5065: полоса Telegram Business — бот, подключённый к аккаунту владельца,
     | принимает business_message и отвечает студенту ОТ ИМЕНИ аккаунта.
     |
     | ВЫКЛ по умолчанию и осознанно: включение означает, что в личке студента
     | начнёт отвечать не человек, а бот, причём «голосом» аккаунта школы. Даже
     | при включённом флаге отправку держат ещё два гейта: право can_reply у
     | подключения и telegram_support_accounts.auto_reply_enabled у аккаунта
     | полосы (H3380-контракт). Откат — один флаг: false + config:cache.
     */
    'telegram_business_bot' => (bool) env('TELEGRAM_BUSINESS_BOT_ENABLED', false),

    /*
     | H3380 (рулинг MG 23-08-2026): шаблонные автоответы D/E/F по привязке S9.
     | Шлётся ТОЛЬКО текст выверенного канреплая (H2339), не LLM, и только на
     | аккаунтах с telegram_support_accounts.auto_reply_enabled=true — проба
     | 2 недели на rusamskrtam. Требует support_dm_auto_reply. Деньги: D2/D3
     | разрешены владельцем на срок испытания; откат — false + config:cache,
     | либо auto_reply_enabled=false на аккаунте.
     */
    // H7591 (рулинг MG 01-11-2026): включено по умолчанию — бот отвечает
    // «как оплатить» шаблоном без человека; откат: SUPPORT_AUTO_REPLY_TEMPLATES=0.
    'support_auto_reply_templates' => (bool) env('SUPPORT_AUTO_REPLY_TEMPLATES', true),

    /*
     | H3380: ack «приняли, ответим» когда автоответить нечем. Не чаще одного
     | раза в services.telegram_support.auto_ack_cooldown_hours на чат; без
     | linked-пользователя не шлём (некуда ставить очередь). Откат: false.
     */
    'support_auto_ack' => (bool) env('SUPPORT_AUTO_ACK', false),

    /*
     | H6767: сэмплинг вариантов ответа суфлёра. При ON ветки ack и template
     | берут текст из одобренного пула (ack — services.telegram_support.
     | auto_ack_variants с fallback на auto_ack_text; template — ВСЕ строки
     | MessageTemplate категории, равномерный выбор вместо «последний
     | updated_at выигрывает»), выбор — RNG в момент отправки, провенанс —
     | в meta dm_auto_sent (variant_id/variant_pool_size/variant_kind).
     | ВЫКЛ по умолчанию: пулы сначала проходят ревью человека (GTD,
     | Отдел заботы / MG), включение — отдельным решением. Откат: false.
     */
    'support_reply_variant_sampling' => (bool) env('SUPPORT_REPLY_VARIANT_SAMPLING', false),

    /*
     | H5450: мгновенный ack вебчата samskrte.ru. Посетитель виджета получает
     | bot-сообщение «приняли, куратор ответит» + ссылку на FAQ сразу после
     | отправки (порог T-Бизнеса 45 с), один раз за cooldown-окно треда
     | (support.webchat_auto_reply.ack_cooldown_hours) — паттерн ack'а H3380.
     | Замещается уверенным FAQ-ответом (support_webchat_live_faq). Откат:
     | false + config:cache.
     */
    'support_webchat_auto_ack' => (bool) env('SUPPORT_WEBCHAT_AUTO_ACK', false),

    /*
     | H5450: живой FAQ-автоответ посетителю вебчата. Категория F (материалы/
     | ДЗ/сертификаты) выше живого порога отвечает цитатой раздела FAQ — тот же
     | BM25-домен порогов support.faq_rag.shadow_min_score*, что и в TG-полосе
     | H3768. Деньги (D) и доступы (E) вычеркнуты В КОДЕ (рулинг R3) — правка
     | конфига не может их включить; гостевой тред не получает фактов LMS.
     | Откат: false + config:cache.
     */
    'support_webchat_live_faq' => (bool) env('SUPPORT_WEBCHAT_LIVE_FAQ', false),

    /*
     | 0YW (RAG grill card 9): F-only citation in the cabinet bot (@samskrtamru_bot,
     | CuratorAi). Category F above the shared F floor answers with the FAQ
     | section verbatim instead of calling the LLM; D/E are banned in code.
     | OFF by default — the live flip stays a human decision (R9/R10).
     | Rollback: false + config:cache.
     */
    'bot_faq_live_f' => (bool) env('BOT_FAQ_LIVE_F', false),

    /*
     | Тестовый режим «бот только для владельца»: пока ВКЛ, ИИ-ответы кабинетного
     | бота (@samskrtamru_bot, lesson-QA и ИИ-куратор) получают только админы из
     | ADMIN_TELEGRAM_ID; остальным — заглушка с «позови куратора». Детерминированный
     | self-service (help/streams/attendance) и триггер «позови куратора» остаются всем.
     | OFF по умолчанию. Откат: false + config:cache.
     */
    'bot_owner_only' => (bool) env('BOT_OWNER_ONLY', false),

    /*
     | H3765 A3 (рулинг R9 плана PLAN_SYSTEMA_TELEGRAM_RAG_SUPPORT_2026H2):
     | ТЕНЕВОЙ режим расширенного автоответа. Пока флаг ВКЛ, на каждой
     | подсказке куратору, которую бот МОГ БЫ отправить студенту сам
     | (BM25-скор выше порога, безопасная категория, привязанный студент),
     | пишется событие dm_shadow_would_send с черновиком и скором — и НИЧЕГО
     | больше. Ни одного лишнего исходящего: инвариант §5 контракта плана —
     | поведение, видимое студенту, байт в байт прежнее.
     |
     | Смысл: через неделю support:shadow-report сверит эти «отправил бы» с
     | тем, что куратор ответил на самом деле, и живое включение автоотправки
     | человек решит по числам, а не по надежде. Сам живой флип — решение
     | человека (R9/R10), эта тень его не заменяет.
     */
    'support_dm_auto_reply_shadow' => (bool) env('SUPPORT_DM_AUTO_REPLY_SHADOW', false),

    /*
     | H3542: мост «незалинкованный партнёр → linked user». Когда автоответ
     | заблокирован ТОЛЬКО отсутствием связи (аудитория канала без кабинета),
     | бот один раз за cooldown-окно отправляет приглашение с capability-
     | ссылкой /support/link/{token}: email → find-or-create беспарольного
     | User (паттерн H324) → linked_user_id на контакте и private-чате. После
     | этого ack/шаблоны/факты отвечают сами. Пер-аккаунтный гейт тот же:
     | telegram_support_accounts.auto_reply_enabled. Денominator бэкфилла —
     | support:send-link-invites --dry. ОТКЛ по умолчанию; включать только на
     | пробном аккаунте (rusamskrtam): SUPPORT_DM_LINK_INVITE=true + config:cache.
     */
    'support_dm_link_invite' => (bool) env('SUPPORT_DM_LINK_INVITE', false),

    /*
     | H3999 (рулинг A5): SLA-развёртка по открытым тредам без ответа. Слот в
     | планировщике молчит, пока флаг выключен; ручной прогон —
     | php artisan support:sla-escalate --dry.
     */
    'support_sla_escalation' => (bool) env('SUPPORT_SLA_ESCALATION', false),

    /*
     | H3999 (рулинг I1b): очередь черновиков в админке рядом с «Аналитикой» —
     | Отправить / Изменить / Пропустить. Пункт меню не показывается, пока
     | флаг выключен.
     */
    'support_draft_queue' => (bool) env('SUPPORT_DRAFT_QUEUE', false),

    /*
     | 24-09-2026: TG-личка человека без привязки к кабинету заводит тред в
     | Helpdesk («Без привязки») — с полем ответа, а не только в read-only
     | «Аналитике». Чистое «привет/спасибо» и служебный 777000 треда не заводят.
     | Висящие чаты догружает php artisan support:open-unlinked-dm-threads.
     */
    'support_unlinked_dm_threads' => (bool) env('SUPPORT_UNLINKED_DM_THREADS', false),

    /*
     | H3242: утренняя сводка вчерашней поддержки в Telegram на ADMIN_TELEGRAM_ID
     | (gasyoun). ВКЛ по умолчанию — админский дайджест по явной просьбе, не
     | студенческий автоответ. Выкл: SUPPORT_DAILY_DIGEST=false + config:cache.
     | Команда support:daily-digest, слот 08:10 Europe/Moscow.
     */
    'support_daily_digest' => (bool) env('SUPPORT_DAILY_DIGEST', true),

    /*
     | H3392: недельный разбор пробы автоответов H3380 («разбираем что пошло
     | не так») на ADMIN_TELEGRAM_ID: счётчики по event_type × kind × категории,
     | подсказки без ответа, объём stale/backlog-пропусков, медиана латентности
     | человеческого ответа после ack/шаблона. ВЫКЛ по умолчанию — новый
     | исходящий контур админам: включение сознательный шаг после первого
     | просмотра (php artisan support:auto-reply-weekly --dry работает и при
     | OFF). Слот расписания — воскресенье 18:00 Europe/Moscow.
     */
    'support_auto_reply_weekly_report' => (bool) env('SUPPORT_AUTO_REPLY_WEEKLY_REPORT', false),

    /*
     | H5452: ежедневный дайджест открытых подсказок куратору, 09:00
     | Europe/Moscow: «Ждут ответа: N чатов / M сообщений; старейший — X ч;
     | 🔥: K». ВЫКЛ по умолчанию — внешний исходящий админам; --dry работает
     | и при OFF (паттерн H3392). Расписание — отдельная cron-строка
     | (урок crontab .92: «своя строка = своя судьба»), не schedule:run.
     */
    'support_hint_daily_digest' => (bool) env('SUPPORT_HINT_DAILY_DIGEST', false),

    /*
     | H5709: недельный отчёт по студенческим вопросам Telegram (понедельник
     | 09:00 Europe/Moscow, support:questions-weekly --send). ВЫКЛ по
     | умолчанию: слот живого поста в чат «Отдел заботы» включается только
     | ПОСЛЕ независимой верификации логики (гейт хендоффа). Ручной прогон —
     | php artisan support:questions-weekly [--dry-run|--send] — работает и
     | при OFF.
     */
    'support_questions_weekly' => (bool) env('SUPPORT_QUESTIONS_WEEKLY', false),

    /*
     | H3462 (рулинг MG 24-08-2026): входящий email как канал поддержки.
     | Ящик zabota@samskrte.ru пересылает почту в проводник (n8n на .91, без
     | нового платного вендора), проводник POSTит payload на
     | /api/webhooks/inbound-email/{secret}; письмо пишется в chat_messages
     | (source='email') с дедупом по Message-ID; нераспознанный отправитель —
     | в видимую очередь (/admin/inbound-emails), не в никуда. ВЫКЛ по
     | умолчанию: маршрут 404. Включение: SUPPORT_INBOUND_EMAIL=true +
     | INBOUND_EMAIL_WEBHOOK_SECRET + config:cache (шаги — DEPLOY_QUEUE H3462;
     | сначала завести ящик и пересылку).
     */
    'support_inbound_email' => (bool) env('SUPPORT_INBOUND_EMAIL', false),

    /*
     | Гео/город посетителя веб-чата в панели куратора (H1196, Jivo-паритет
     | Pillar 1). Когда ВКЛ, при первом сообщении посетителя его IP резолвится
     | асинхронно (ResolveVisitorGeoJob → VisitorGeoResolver, драйвер из
     | config/support_geo.php) в город/регион/страну и показывается в Helpdesk —
     | как «из какого города пишет» в админке Jivo. ВЫКЛ по умолчанию: entry_url/
     | referrer треда пишутся ВСЕГДА (дёшево, без внешних вызовов), но город не
     | запрашивается, пока флаг OFF и/или драйвер support_geo = null. Внешний
     | геопровайдер — сознательный прод-шаг (лицензия/приватность/152-ФЗ), @DECIDE MG.
     */
    'support_visitor_geo' => (bool) env('SUPPORT_VISITOR_GEO', false),

    /*
     | Продажа записей завершённых курсов (H266, тикет M1, #190). Когда ВКЛ, лендинг
     | завершённого курса (Course::is_completed) с активным тарифом-записью
     | (Tariff::is_recording) переключает CTA с «Записаться» на «Купить запись» —
     | см. Course::sellsRecordings(). Доступ/цена не меняются: покупка записи идёт
     | тем же key-based чекаутом (accessKey() → 'full'/'block_N') и открывает уроки
     | через тот же PaymentObserver::grantAccess(). ВЫКЛ по умолчанию — это
     | deploy-рубильник: пока флаг OFF, витрина ведёт себя как раньше.
     */
    'course_recordings_sales' => (bool) env('COURSE_RECORDINGS_SALES', false),

    /*
     | Обогащение словарных entity-страниц /slovar/{slug} корпусной Sa→Ru глоссой
     | (H344, тикет SEO-P2/9). Когда ВКЛ, на странице слова показывается блок
     | «Корпусные значения» из ВЕНДОРНОГО статического фида
     | resources/data/sa_ru_glossary.json (DCS-attested, наши собственные
     | производные данные — НЕ живая зависимость от kosha/сиблинг-репо), а JSON-LD
     | DefinedTerm.description дополняется этими значениями. Никакого LLM: только
     | данные из фида. ВЫКЛ по умолчанию — это deploy-рубильник; снятие noindex и
     | индексация — территория H210/человека, этим флагом не управляется. Пока флаг
     | OFF — /slovar ведёт себя ровно как в Wave 0 (H204).
     */
    'slovar_enrichment' => (bool) env('SLOVAR_ENRICHMENT', false),

    /*
     | Импорт демонстрационной SRS-колоды из kosha (H955, last-mile pipeline
     | Rung B1). Когда ВКЛ, `php artisan srs:import-kosha-b1-demo` читает
     | ВЕНДОРНЫЙ статический фид resources/data/kosha_srs_deck_b1_demo.json
     | (kosha-srs-deck-b1-demo, наши собственные производные данные — НЕ живая
     | зависимость от kosha) и создает одну системную колоду Saraswati SRS.
     | Тот же паттерн, что и slovar_enrichment. ВЫКЛ по умолчанию — команда
     | при выключенном флаге ничего не пишет и завершается с предупреждением.
     */
    'kosha_srs' => (bool) env('KOSHA_SRS', false),

    /*
     | Subhāṣita audio SRS deck (H4474, stages 1–3). Когда ВКЛ,
     | `php artisan subhashita:import-audio-deck` читает ВЕНДОРНЫЙ статический
     | фид resources/data/subhashita_srs_deck.json (59 записей, сведённых
     | с номерами Бётлингка манифестом H4474) и создаёт системную колоду SRS.
     | Аудио-кнопка в карточке работает после `subhashita:push-audio` (файлы
     | заливаются в public-диск из Яндекс.Диска; права подтверждены MG
     | 14-09-2026 «все свои»). Тот же паттерн, что и kosha_srs. ВЫКЛ по
     | умолчанию — команда при выключенном флаге ничего не пишет.
     */
    'subhashita_srs' => (bool) env('SUBHASHITA_SRS', false),

    /*
     | Reader-as-a-service demo (H959, last-mile pipeline Hop A). Когда ВКЛ,
     | /reading/kosha-demo рендерит ВЕНДОРНЫЙ статический фид
     | resources/data/kosha_reading_pack_nala_1.json (kosha's dcs-reading-pack-nala-1,
     | наши собственные производные данные — НЕ живая зависимость от kosha) —
     | текст построчно, каждое слово раскрывается (native <details>) с леммой,
     | морфологией и глоссой. ВЫКЛ по умолчанию — маршрут отвечает 404, ровно
     | как /slovar до включения. Тот же паттерн, что и slovar_enrichment/kosha_srs.
     */
    'kosha_reader' => (bool) env('KOSHA_READER', false),

    /*
     | Sanskrit-HUB L5 Workstream-A v0 (H1463): /transliterate playground +
     | internal CascadeLemmatizer. Когда ВКЛ, /transliterate рендерит клиентский
     | IAST→деванагари+SLP1 playground на vendored sanskrit-util (CDSL).
     | ВЫКЛ по умолчанию — маршрут отвечает 404 (prod-inert, как kosha_reader).
     | Lemmatizer HTTP route нет — только внутренний сервис.
     | H2763: публичный /sanskritorium — тот же playground, без флага (indexable).
     */
    'hub_transliterate' => (bool) env('HUB_TRANSLITERATE', false),

    /*
     | RQ4 user study (H987, SanskritGrammar docs/RQ4_EVALUATION_PROTOCOL_2026.md):
     | on-ramp-first vs Талмуд-first learning-gain/retention study. Когда ВКЛ,
     | /rq4-study открывает согласие+анкету → распределение по группам
     | (стратифицированная минимизация по уровню подготовки) → диагностика
     | (ВЕНДОРНЫЙ фид resources/data/rq4_item_bank.json, kosha lemma_frequency-
     | ранжированные корни, H984) → +4 недели напоминание через существующую
     | ScheduledReminder-инфраструктуру. Текст согласия — черновик MG на ревью
     | (протокол §6.4 открыт). ВЫКЛ по умолчанию — маршрут отвечает 404, никто
     | не может записаться, пока флаг не включен человеком.
     */
    'rq4_study' => (bool) env('RQ4_STUDY', false),

    /*
     | Подписка на рассылку (H324): GitHub-стиль инлайн-бокс «Подписаться на
     | рассылку». Не-студент вводит ТОЛЬКО email → find-or-create облегчённого
     | кабинетного User (без пароля), письмо с одноразовой magic-ссылкой в личный
     | кабинет + несколько лид-магнитов на бесплатной «полке подписчика». Пишем и
     | Lead-строку (CRM/UTM-атрибуция) — лид→пользователь→оплата не рвётся.
     | Включён по умолчанию с 09-07-2026 (H388: виджет размещён на главной
     | витрине, /{main.blade.php}, тёмный вариант перед footer-CTA) — можно
     | выключить аварийно через NEWSLETTER_SUBSCRIBE_ENABLED=false в .env.
     | Пока флаг OFF, виджет не рендерится, а маршруты /subscribe и
     | /magic/{token} отдают 404. Доступ к платным урокам/тарифам этот флаг НЕ
     | трогает — полка подписчика ортогональна key-based доступу (см.
     | docs/newsletter-subscribe.md).
     */
    'newsletter_subscribe' => (bool) env('NEWSLETTER_SUBSCRIBE_ENABLED', true),

    /*
     | «Книжный клуб» — оплата доставки книг кампании planeta 219924 (H8195).
     | Книги уже оплачены на кампании; товар продаёт ТОЛЬКО доставку (РФ 300 ₽
     | за посылку до 2 кг, заграница — по таблице в config/book_club.php).
     | ВЫКЛЮЧЕН по умолчанию — deploy-рубильник: пока флаг OFF, маршруты
     | /knizhny-klub/dostavka отдают 404 и на сайте ничего не меняется.
     | Включить: BOOK_CLUB_DELIVERY=true в .env + config:cache.
     */
    'book_club_delivery' => (bool) env('BOOK_CLUB_DELIVERY', false),

    /*
     | «Книжный клуб» — МАГАЗИН (H8412): витрина /knizhny-klub/kupit продаёт
     | книгу «Школьные лекции» 1000 ₽ × N + доставку (или самовывоз), остаток
     | ведётся в Filament-админке (books.stock). Отдельный рубильник от доставки
     | участникам кампании: ВЫКЛЮЧЕН по умолчанию — пока флаг OFF, маршруты
     | /knizhny-klub/kupit отдают 404 и прод-поведение не меняется.
     | Включить: BOOK_CLUB_SHOP=true в .env + config:cache.
     */
    'book_club_shop' => (bool) env('BOOK_CLUB_SHOP', false),

    /*
     | Консолидированный дашборд посещаемости (GetCourse-паритет GC-B2, H553):
     | rate по студенту/группе/курсу, тренд по неделям, список хронических
     | неявок, экспорт CSV — поверх уже существующих ClassAttendanceService /
     | WebinarAttendance, без новой логики подсчёта. ВЫКЛ по умолчанию — это
     | deploy-рубильник; пороги — в config/attendance.php.
     */
    'attendance_dashboard' => (bool) env('ATTENDANCE_DASHBOARD', false),

    /*
     | Предварительные предупреждения студента о занятии (H2317): «не приду /
     | не уверен / опоздаю / уйду раньше» из личного кабинета (календарь) и
     | self-service бота TG/VK (в т.ч. короткий текст в чате группы). ВЫКЛ по
     | умолчанию — deploy-рубильник. Миграция schedule_attendance_notices
     | аддитивная; пока флаг OFF UI и перехват фраз no-op.
     */
    'attendance_notices' => (bool) env('ATTENDANCE_NOTICES', false),

    /*
     | Дашборд наблюдаемости поддержки (W3.3, H597): здоровье userbot-сессий,
     | лаг синка, доля успешной доставки исходящих, объём обращений к LLM —
     | read-only поверх существующих агрегатов (SupportDailyRollup,
     | TelegramSupportAccount, SupportAiReplyEvent), без новой логики записи.
     | ВЫКЛ по умолчанию — deploy-рубильник по образцу attendance_dashboard.
     */
    'support_observability' => (bool) env('SUPPORT_OBSERVABILITY', false),

    /*
     | Дневные rollup'ы ВЕБ-стороны поддержки (H1837, S10): агрегация
     | `chat_messages` (веб-виджет, VK-бот, TG-student-бот) в те же
     | `support_daily_rollups`, что и TG-support, с тем же KPI
     | «unresolved-after-N-hours» и той же классификацией топиков. Закрывает
     | асимметрию, из-за которой deflection-отчёты (S2/S7) и поиск контент-дыр
     | (CAI3) не видели веб-канал вовсе.
     |
     | ВЫКЛ по умолчанию: это НОВЫЙ always-on путь записи (почасовая команда
     | support:rollup-web) — включать сознательным deploy-шагом. Пока флаг OFF,
     | команда — no-op, веб-строк не появляется, а дашборды показывают ровно те
     | же TG-числа, что и до H1837. Пороги/окна — в config/support.php (rollup).
     */
    'support_web_rollups' => (bool) env('SUPPORT_WEB_ROLLUPS', false),

    /*
     | Проактивный монитор посетителей веб-чата (H1197, Jivo-паритет Pillar 2).
     | Когда ВКЛ, виджет витрины шлёт presence-beacon (POST /support/presence),
     | сервер держит эфемерную строку support_visitor_presences (город из
     | S1-резолвера, текущая страница, время на сайте), а куратор в Filament-
     | странице «Посетители онлайн» видит живой список и может НАПИСАТЬ ПЕРВЫМ —
     | сообщение всплывает в виджете молчащего посетителя. ВЫКЛ по умолчанию: при
     | выключенном флаге beacon-эндпоинт ничего не пишет (enabled:false), страница
     | куратора скрыта, виджет ведёт себя как прежде. Это самый чувствительный по
     | приватности слой (отслеживание анонимного посетителя, 152-ФЗ) — включение
     | сознательный прод-шаг с юридическим согласием, @DECIDE MG. Тонкие окна
     | (интервал beacon, окно «онлайн», TTL) — в config/support_presence.php.
     */
    'support_visitor_presence' => (bool) env('SUPPORT_VISITOR_PRESENCE', false),

    /*
     | Захват лида в веб-виджете поддержки (H1199, Jivo-паритет S4/5, требование
     | 3 из ROADMAP_JIVO_VISITOR_PARITY §1). Когда ВКЛ, форма виджета получает
     | необязательные поля телефон/почта; при первом сообщении с заполненным
     | контактом пишется Lead-строка (реюз паттерна newsletter_subscribe H324:
     | UTM из CaptureAttribution-сессии, dedup по email) — SupportLeadCaptureService,
     | идемпотентно (thread.lead_captured_at). Вне деловых часов
     | (config/support_hours.php) виджет показывает оффлайн-копирайт «оставьте
     | почту — напишем вам», не блокируя отправку (контакты остаются
     | необязательными — см. роадмап). ВЫКЛ по умолчанию — деплой-рубильник.
     */
    'support_lead_capture' => (bool) env('SUPPORT_LEAD_CAPTURE', false),

    /*
     | Обязательная тема при закрытии диалога в Helpdesk (H2381, Jivo Phase 4).
     | Когда ВКЛ, SupportConversationManager::closeWithTopic / Helpdesk resolve
     | требуют category из SupportTopicRule (+ other/uncategorized). История
     | пишется в support_conversation_topics (append-only). ВЫКЛ по умолчанию —
     | close без темы остаётся допустимым (обратная совместимость).
     */
    'support_required_close_topic' => (bool) env('SUPPORT_REQUIRED_CLOSE_TOPIC', false),

    /*
     | Follow-up задачи из Helpdesk-диалога (H2381): reuse FollowUpTask с
     | support_conversation_id + note, без новой таблицы и без смешения с CRM
     | (crm_follow_up_tasks) или академическими ScheduledReminder.
     | ВЫКЛ по умолчанию — deploy-рубильник.
     */
    'support_follow_up_tasks' => (bool) env('SUPPORT_FOLLOW_UP_TASKS', false),

    /*
     | Жёсткая ёмкость промокодов через timed reservations. Когда ВКЛ, живой
     | pending держит usage slot до TTL ссылки Точки (30 мин) + webhook-буфера
     | (10 мин), null-expiry легаси держится до ручной сверки, а paid-reversal
     | освобождает used_count. ВКЛ по умолчанию (MG 01-08-2026 capacity + reaper):
     | opt-out CHECKOUT_PROMO_RESERVATIONS=false. Требует payment_link_expires_at
     | (миграция 2026_07_18) + reaper для снятия брошенных броней. См.
     | MONEY_FALSE_ECONOMY_DARK_FLAGS_2026.
     */
    'checkout_promo_reservations' => (bool) env('CHECKOUT_PROMO_RESERVATIONS', true),

    /*
     | Разрешает единственную автоматическую запись команды
     | payments:audit-checkout-integrity --apply-safe: пересчёт promo.used_count
     | из paid non-conditional платежей. ВЫКЛ по умолчанию; отрицательные кошельки,
     | исторические депозиты и legacy pending команда не исправляет никогда.
     */
    'checkout_integrity_safe_repairs' => (bool) env('CHECKOUT_INTEGRITY_SAFE_REPAIRS', false),

    /*
     | Авторитетная проверка активности тарифа в POST /payment/create. Когда ВКЛ,
     | выключенный тариф возвращает 404 до создания гостя, Payment и банковской
     | ссылки. ВКЛ по умолчанию (MG 01-08-2026 false-economy): opt-out
     | CHECKOUT_INACTIVE_TARIFF_GUARD=false. См. MONEY_FALSE_ECONOMY_DARK_FLAGS_2026.
     */
    'checkout_inactive_tariff_guard' => (bool) env('CHECKOUT_INACTIVE_TARIFF_GUARD', true),

    /*
     | Подсказка про оплату картой после перехода НСПК на сертификаты Минцифры
     | (19-11-2026): в чекауте под кнопкой оплаты и в TG-напоминаниях об оплате —
     | «ошибка браузера → СБП или Яндекс Браузер». Только текст, деньги и доступ
     | не трогает. ВКЛ; выключить CHECKOUT_CARD_CERT_HINT=false, когда браузеры
     | начнут доверять сертификатам. App\Support\CardCertHint.
     */
    'checkout_card_cert_hint' => (bool) env('CHECKOUT_CARD_CERT_HINT', true),

    /*
     | Чекаут целого блока, который у вошедшего студента уже оплачен (16-11-2026:
     | сохранённые ссылки прошлого месяца → второй платёж за оплаченные блоки).
     | Когда ВКЛ, /checkout/{tariff} вместо формы показывает «Блок N уже оплачен»
     | и кнопку следующего неоплаченного блока, а POST /payment/create отказывает
     | до создания Payment. Подарок и половины блоков не затрагиваются.
     | App\Services\Checkout\AlreadyPaidBlockGuard. Money-контур: OFF по умолчанию.
     */
    'checkout_already_paid_block_guard' => (bool) env('CHECKOUT_ALREADY_PAID_BLOCK_GUARD', false),

    /*
     | Сериализация реферального кошелька в чекауте. Когда ВКЛ, транзакция первым
     | действием перечитывает и блокирует строку users, а расчёт/списание кредита
     | использует только это DB-значение. ВКЛ по умолчанию (MG 01-08-2026):
     | CHECKOUT_REFERRAL_CREDIT_LOCK=false to opt out.
     */
    'checkout_referral_credit_lock' => (bool) env('CHECKOUT_REFERRAL_CREDIT_LOCK', true),

    /*
     | Обратимость депозитного зачёта. Когда ВКЛ, реальный переход оплаты из
     | paid/success в failed/canceled возвращает ровно deposit_credit_applied в
     | оплаченные deposit/trial строки (LIFO, под row-lock), сохраняя маркер
     | покупки для аудита и повторной оплаты. ВКЛ по умолчанию (MG 01-08-2026):
     | CHECKOUT_DEPOSIT_REVERSAL=false to opt out.
     */
    'checkout_deposit_reversal' => (bool) env('CHECKOUT_DEPOSIT_REVERSAL', true),

    /*
     | Ридер (reaper) брошенных чекаутов (H1358): payments:expire-stale-checkouts
     | переводит зависшие pending-платежи старше config('checkout.legacy_pending_days')
     | (для чекаутов с timed промо-бронью — старше PromoCode::WEBHOOK_BUFFER_MINUTES)
     | в failed, что через существующий Payment::booted() автоматически возвращает
     | списанную прану, зачтённый реферальный кредит и зачтённый депозит и
     | освобождает промо-слот. Deposit/trial/paypal/conditional строки — вне области:
     | не трогаются никогда. Гонка с банковским вебхуком закрыта построчным
     | lockForUpdate внутри транзакции (тот же паттерн, что и WebhookController).
     |
     | ВКЛ по умолчанию (MG 01-08-2026): держать reaper dark — ложная экономия
     | (stale pending держат резервы; «не трогать деньги cron'ом» = вредительство).
     | Opt-out: CHECKOUT_STALE_ORDER_EXPIRY=false + config:cache. См.
     | docs/MONEY_FALSE_ECONOMY_DARK_FLAGS_2026.md. Dry-run без --apply всегда.
     */
    'checkout_stale_order_expiry' => (bool) env('CHECKOUT_STALE_ORDER_EXPIRY', true),

    /*
     | Промокод переживает обновление сессии в чекауте (H1396 §1). Промокод жил
     | ТОЛЬКО в сессии; анти-419 обновление CSRF-токена могло выдать НОВУЮ пустую
     | сессию, а remember-me пере-аутентифицировал пользователя — он проскакивал
     | auth()->check() с потерянным session('promo_code') и уходил в банк на ПОЛНУЮ
     | сумму, хотя кнопка показывала скидку (money-core, повтор H071 #13 через другую
     | дверь). Когда ВКЛ: промокод несётся в скрытом поле формы и пере-резолвится в
     | createPayment АВТОРИТЕТНО (клиентское значение forgeable → те же правила
     | isValid/appliesToCourse/redeemedByUser/hasCapacity). Валиден → скидка списывается
     | заново; протух между показом и сабмитом → НЕ уходим молча в банк на полную и НЕ
     | отказываем, а показываем явное подтверждение новой цены (RULED 20-07-2026 MG),
     | и заказ создаётся ровно на подтверждённую сумму. ВКЛ по умолчанию
     | (MG 01-08-2026 false-economy): OFF = lost promo → full price. Opt-out
     | CHECKOUT_PROMO_SURVIVES_SESSION=false.
     */
    'checkout_promo_survives_session' => (bool) env('CHECKOUT_PROMO_SURVIVES_SESSION', true),

    /*
     | Защита денежного вебхука Точки (H1359). Когда ВКЛ, WebhookController
     | отклоняет три класса опасных доставок: (a) повтор уже виденного тела
     | события (event_hash) — идемпотентный 200-no-op; (b) success для платежа,
     | который был оплачен и затем отменён/возвращён (resurrection) — не даёт
     | воскресить доступ/депозит/промо/реферала; (c) сумму из банка, расходящуюся
     | с payments.amount сверх config('checkout.webhook_amount_tolerance').
     | Журнал payment_webhook_events пишется ВСЕГДА. ВКЛ по умолчанию
     | (MG 01-08-2026): TOCHKA_WEBHOOK_GUARD=false to opt out.
     */
    'tochka_webhook_guard' => (bool) env('TOCHKA_WEBHOOK_GUARD', true),

    /*
     | Фискализация через Digital Kassa вместо облачной кассы Точки. Когда ВКЛ,
     | TochkaPaymentService создаёт ссылку нефискальным /payments, помечает платёж
     | fiscal_provider=digitalkassa, а WebhookController после перехода в paid
     | ставит IssueDigitalKassaReceiptJob. Провайдер фиксируется НА ПЛАТЕЖЕ в момент
     | создания ссылки — переключение флага не даёт двойного чека по уже выданным
     | ссылкам. Default OFF. Включение: DIGITALKASSA_RECEIPTS=true + config:cache.
     */
    'digitalkassa_receipts' => (bool) env('DIGITALKASSA_RECEIPTS', false),

    /*
     | H3280: live Tochka ClosingAvailable on /admin/teacher-salaries.
     | Read-only Open Banking GET. Default OFF. Enable: TOCHKA_BALANCE_ON_SALARIES=true
     | + config:cache. Teachers on «Моя зарплата» never see it (RoleGate::accounting).
     */
    'tochka_balance_on_salaries' => (bool) env('TOCHKA_BALANCE_ON_SALARIES', false),

    /*
     | H3280: ISO-week teacher payout due calendar.
     | Default OFF. Enable: TEACHER_WEEKLY_PAYOUT_CALENDAR=true + config:cache.
     | Read-only. Never writes teacher_payouts / payments.
     */
    'teacher_weekly_payout_calendar' => (bool) env('TEACHER_WEEKLY_PAYOUT_CALENDAR', false),

    /*
     | H3532: таб «Год» на календаре выплат (52 ISO-недели × все получатели,
     | формулы ×92 %, балансы Точка/PayPal). Default OFF — при OFF страница
     | рендерится байт-в-байт как прежде (H3280), новых запросов нет.
     | Enable: TEACHER_PAYOUT_YEAR_VIEW=true + config:cache. Read-only
     | по money-таблицам; пишет только finance_snapshots (ручной PayPal-баланс).
     */
    'teacher_payout_year_view' => (bool) env('TEACHER_PAYOUT_YEAR_VIEW', false),

    /*
     | «Telegram-вход» в кабинет (CABINET_ADOPTION_ROADMAP P2, 28-08-2026):
     | студент пишет студент-боту /start или /вход — если его Telegram уже
     | привязан (users.telegram_id), бот выдаёт ОДНОРАЗОВУЮ magic-ссылку входа
     | (purpose tg_login, TTL 15 мин, маршрут /tg-login/{token}). Владение
     | Telegram здесь и есть фактор подлинности. ВЫКЛ по умолчанию — это вход
     | в кабинет через чат; включение в проде — отдельный ops-шаг владельца
     | (TELEGRAM_CABINET_LOGIN=true + config:cache).
     */
    'telegram_cabinet_login' => (bool) env('TELEGRAM_CABINET_LOGIN', false),

    /*
     | Под-режим «Telegram-входа» для тех, кто не может даже открыть сайт:
     | непривязанный студент присылает боту email заказа → матч по нормализо-
     | ванному email СРЕДИ ОПЛАЧИВАВШИХ (кабинетная аудитория), staff (admin/
     | manager/super_admin) исключён; привязываем telegram_id и выдаём ссылку
     | входа.
     | Размен «знает email = получит доступ» — тот же, что у разрешённой
     | владельцем «самопроверки входа», но сильнее (тут не перечисление, а
     | доступ), поэтому отдельный флаг + @DECIDE владельца на включение.
     | Работает только вместе с telegram_cabinet_login.
     | Enable: TELEGRAM_CABINET_EMAIL_LINK=true + config:cache.
     */
    'telegram_cabinet_email_link' => (bool) env('TELEGRAM_CABINET_EMAIL_LINK', false),

    /*
     | Самообслуживание «/кабинет <email>» (02-09-2026): непривязанный студент
     | одной командой в личке бота создаёт себе кабинет (Free-tier плейлисты,
     | как при self-register H3643) и получает одноразовую magic-ссылку входа.
     | Щиты: ≤1 создание на telegram_id навсегда; существующий email не
     | перезаписывается и не привязывается по голому знанию email (угон-риск) —
     | мягкий отказ; пароли random и наружу не уходят.
     | Enable: TELEGRAM_CABINET_PROVISION=true + config:cache.
     */
    'telegram_cabinet_provision' => (bool) env('TELEGRAM_CABINET_PROVISION', false),

    /*
     * Мягкое подтверждение почты кабинета из /кабинет (27-11-2026): на email
     * уходит одноразовая ссылка, которая ставит email_verified_at и логинит.
     * Вход по ссылке из бота работает и без подтверждения — онбординг не рвём.
     * Default OFF; включать после выката.
     */
    'cabinet_email_verification' => (bool) env('CABINET_EMAIL_VERIFICATION_ENABLED', false),

    /*
     | H2304 spec 2: «у курса нет групп доступа» = throw в Payment::grantAccess()
     | (fail closed на всех платных маршрутах: zero-price checkout, Filament,
     | PayPal, PayPal-claim, conditional, импорт), а не log-and-return «оплачено
     | без доступа». Tochka-вебхук имеет собственную независимую проверку (H2085)
     | и от этого флага не зависит. Money-контур: дефолт OFF, включение в проде —
     | отдельный ops-шаг (GRANT_ACCESS_FAIL_CLOSED=true + php artisan config:cache).
     */
    'grant_access_fail_closed' => (bool) env('GRANT_ACCESS_FAIL_CLOSED', false),

    /*
     | H4396 (census PAYWALL_CENSUS_2026-09-08 §C.1): expiry predicate on
     | payment-keyed access. Conditional («под обещание») payments несут
     | тариф-ключи только пока живо их обещание: status=active и promised_at
     | ещё не прошёл. Реальные платежи фильтр не трогает (оплатил = владеет
     | навсегда — продуктовое правило), условные с истёкшим/отменённым/
     | исполненным/осиротевшим обещанием ключей больше не дают.
     | Money-контур: дефолт OFF, включение в проде — отдельный ops-шаг
     | (CONDITIONAL_ACCESS_EXPIRY=true + php artisan config:cache), та же
     | постановка, что у grant_access_fail_closed (H2085 discipline).
     */
    'conditional_access_expiry' => (bool) env('CONDITIONAL_ACCESS_EXPIRY', false),

    /*
     | H4672: ежесуточный synthetic-pay SLI-пробник денежной оси. Гонит
     | ИСКЛЮЧИТЕЛЬНО мок-вебхук (подписанный SLI-ключом, не боевым банковским)
     | на dedicated test-пользователя/курс — реальных денег НЕ трогает (ruling
     | MG 14-09-2026: живой банковский платёж остаётся ручным шагом человека,
     | не автономного агента). Money-контур: дефолт OFF, включение в проде —
     | отдельный ops-шаг (MONEY_SLI_SYNTHETIC_PAY=true + php artisan config:cache)
     | ПОСЛЕ первого зелёного ручного прогона `money:sli-synthetic-pay --dry`.
     */
    'money_sli_synthetic_pay' => (bool) env('MONEY_SLI_SYNTHETIC_PAY', false),

    /*
     | H4930 (E002 layer 1): sentinel_breaker over the Tochka webhook's
     | paid->access grant — the only automatic "paid" mutation of payments/
     | access in prod (TochkaWebhookTest's own description). Default OFF —
     | fail-open with no library, no flag, or the CLI erroring is identical
     | to today's behaviour; the breaker can only ADD a refusal above a
     | budget, never grant access it wouldn't have granted anyway.
     */
    'money_mutation_breaker' => (bool) env('MONEY_MUTATION_BREAKER', false),

    /*
     | H4672: почасовая read-only сверка денежной оси — webhook success-rate
     | (payment_webhook_events), grant-покрытие (класс H2085: paid без доступа),
     | объём paid-платежей за час. Ничего не пишет в payments/webhook events.
     | Money-контур: дефолт OFF, включение — MONEY_SLI_HOURLY_RECONCILE=true +
     | php artisan config:cache.
     */
    'money_sli_hourly_reconcile' => (bool) env('MONEY_SLI_HOURLY_RECONCILE', false),

    /*
     | H4456 (рулинг MG 09-09-2026): окна доступа course_access_windows.
     | Строка (user, course) с ends_at в прошлом закрывает доступ, открываемый
     | РЕАЛЬНЫМИ платежами курса (ends_at = NULL — вечный доступ по именному
     | исключению). Деньги (строки платежей) не трогаются. Дефолт OFF,
     | прод-флип — отдельный ops-шаг (COURSE_ACCESS_WINDOWS=true), та же
     | постановка, что у conditional_access_expiry выше.
     */
    'course_access_windows' => (bool) env('COURSE_ACCESS_WINDOWS', false),

    /*
     | Telegram Track C (H164, Uprava/docs/DECISIONS_telegram_harvester.md D7-D11):
     | second bot account @zapisi_ORSbot (class-booking chat) — go-forward webhook
     | capture + media download + class-reminder scheduler. ВЫКЛ по умолчанию —
     | deploy-рубильник; включается после заполнения токена/секрета в
     | MarketingSetting (админка) и отключения privacy mode у бота (@BotFather,
     | GTD @DO). Webhook сам fail-closed по секрету независимо от флага; пока флаг
     | OFF, команда zapisi:remind-classes ничего не шлёт (early-return).
     */
    'telegram_zapisi_bot' => (bool) env('TELEGRAM_ZAPISI_BOT_ENABLED', false),

    /*
     | Возврат к входу при истёкшей сессии в чекауте (H1396 §2). Залогиненный
     | студент, чья сессия протухла между показом страницы и сабмитом, приходит в
     | POST /payment/create уже НЕ авторизованным. Форму ему показывали БЕЗ гостевых
     | полей (они рендерятся только в @guest), поэтому дефолтная guest-required
     | валидация выдавала четыре ошибки на полях, которых он не видел, а если он
     | вводил свой же email — жёсткий отказ «у вас уже есть аккаунт». Обычный 419 был
     | строго удобнее. Когда ВКЛ: такой сабмит (скрытая метка checkout_authed=1 без
     | активной сессии) уводит студента на /login с intended-возвратом к оплате того
     | же тарифа, вместо гостевой формы, которую он не видел. ВКЛ по умолчанию
     | (MG 01-08-2026): CHECKOUT_SESSION_LAPSE_RELOGIN=false to opt out.
     */
    'checkout_session_lapse_relogin' => (bool) env('CHECKOUT_SESSION_LAPSE_RELOGIN', true),

    /*
     | Подписанный URL возврата из банка (H1396 §3). TochkaPaymentService слал банку
     | неподписанные redirectUrl/failRedirectUrl, а PaymentController::success()
     | опознавал заказ по auth()->id() + latest('id') — Точка не передаёт id заказа
     | обратно. В in-app WebView (Telegram) редирект из банка может уйти в
     | SFSafariViewController/Safari — ДРУГУЮ cookie jar: реально оплативший студент
     | попадал на гостевой экран «Войдите в аккаунт» для аккаунта с авто-сгенерённым
     | паролем, которого он никогда не задавал; плюс «последний платёж юзера» показывал
     | НЕ тот заказ при двух pending. Когда ВКЛ: возврат несёт подписанный payment id
     | (URL::signedRoute), и success/fail опознают точный заказ по валидной подписи,
     | переживая потерю cookie; при OFF или без подписи — прежнее поведение по сессии.
     | ВКЛ по умолчанию (MG 01-08-2026): CHECKOUT_SIGNED_RETURN_URL=false to opt out.
     */
    'checkout_signed_return_url' => (bool) env('CHECKOUT_SIGNED_RETURN_URL', true),

    /*
     | Homegrown email-campaign engine (H1449 W1b, Anton ops-gaps plan): compose
     | a рассылка, segment recipients, per-recipient open/click tracking, и
     | «Догнать неоткрывших» (resend to non-openers). Когда ВЫКЛ (по умолчанию):
     | CampaignResource скрыт из Filament, /e/o и /e/c ничего не трекают (404),
     | CampaignSender/SendCampaignRecipient ничего не отправляют (early-return) —
     | прод-инертен byte-в-byte. Транспорт-агностичен: письма идут через тот же
     | mail-мейлер, что и транзакционные (см. docs/mail-esp.md, D6). Включение —
     | EMAIL_CAMPAIGNS=true + config:cache после реальной сегментации на staging.
     */
    'email_campaigns' => (bool) env('EMAIL_CAMPAIGNS', false),

    /*
     | In-video resume (H1450, Anton ops-gaps W2): «продолжить с HH:MM» в плеере
     | урока + прогресс-сигнал max_position_seconds. Позиция копится в
     | lesson_views ВСЕГДА через существующий POST /api/heartbeat (аддитивные
     | колонки, ничего не меняет для старых запросов без position/duration) —
     | флаг управляет только клиентским JS: пока ВЫКЛ, плеер не шлёт position/
     | duration и не показывает баннер «продолжить», ведёт себя ровно как до
     | H1450. Один адаптер на хост (YouTube/RuTube/VK/Kinescope/Vimeo, D8),
     | деградирует без ошибки, если у хоста нет API текущей позиции.
     */
    'video_resume' => (bool) env('VIDEO_RESUME', false),

    /*
     | Kinescope pilot on ONE flagship course (H1451, Anton ops-gaps W3).
     | Когда ВКЛ + video.kinescope_pilot_course_id совпадает с course.id,
     | плеер урока рендерит Kinescope iframe из lesson.video_url (если URL
     | kinescope.io) и подключает Player SDK (reuse W2 video-resume adapter).
     | Все остальные курсы/хосты — без изменений. ВЫКЛ по умолчанию.
     */
    'kinescope_pilot' => (bool) env('KINESCOPE_PILOT', false),

    /*
     | Клип-маркетинг (H1452, Wave 4 Anton ops-gaps): n8n/ffmpeg нарезает
     | опубликованную лекцию по уже существующим AI-таймкодам (без пересчёта
     | границ) на самостоятельные фрагменты и грузит их в VK Video/Clips;
     | callback пишет LectureClip-строки, куратор в Filament отмечает ~3
     | бесплатных на лекцию. Когда ВЫКЛ: исходящий "нарежь лекцию" вебхук не
     | диспатчится, входящий callback-роут отдаёт 404, LectureClipResource
     | скрыт — прод-инертно. Включение требует VK-приложения с Video/Wall
     | скоупом (человеческий шаг, см. DEPLOY_QUEUE.md) —
     | CLIP_MARKETING_ENABLED=true + config:cache после ревью.
     */
    'clip_marketing' => (bool) env('CLIP_MARKETING_ENABLED', false),

    /*
     | Content engine (n8n lecture content, Wave 1 of 5): мастер-флаг генерации
     | ContentCandidate из лекций — ranked-span dispatch в DispatchLectureClip-
     | ExtractionJob и sync LectureClip → ContentCandidate. Когда ВЫКЛ:
     | LessonObserver не диспатчит нарезку, ContentCandidateSync всё ещё
     | зеркалит существующие LectureClip-строки (дешёвая идемпотентная запись,
     | не публикация), но Filament-ресурс ContentCandidate скрыт. Wave 2–5
     | (social/faq/article/study generators) читают этот же флаг.
     */
    'content_from_lectures' => (bool) env('CONTENT_FROM_LECTURES', false),

    /*
     | VK/ORS content calendar (H1564, plan PLAN_SYSTEMA_VK_ORS_CONTENT_CALENDAR):
     | import vk-ors derived CSVs, seed monthly slots, Filament «Календарь
     | контента». Когда ВЫКЛ: команды seed/import safe no-op или работают
     | без UI; ресурс календаря скрыт. Авто-публикация в ВК — отдельный
     | флаг content_calendar_autopilot (Wave 5, H1568), не этот.
     */
    'content_calendar' => (bool) env('CONTENT_CALENDAR_ENABLED', false),

    /*
     | Auto-publish due calendar slots via n8n (H1568 Wave 5). Default OFF.
     | W1 does not read this flag.
     */
    'content_calendar_autopilot' => (bool) env('CONTENT_CALENDAR_AUTOPILOT', false),

    /*
     | Автопилот канала @rusamskrtam (H3930, Phase 1): stories:publish-due
     | шлёт approved+due текстовые story_posts в канал магнит-ботом
     | (MarketingSetting.tg_bot_token). Default OFF — прод-инертен, ноль HTTP.
     | Photo/video строки скипаются с журналом до Phase 2 (MTProto stories).
     */
    'telegram_story_publisher' => (bool) env('TELEGRAM_STORY_PUBLISHER', false),

    /*
     | Персона @rusamskrtam: user-сториз через MadelineProto (H3964, Phase 2).
     | stories:publish-story шлёт approved+due строки lane=persona СВОИМ
     | профилем (user stories, без админ-прав канала). Default OFF —
     | прод-инертен: ноль HTTP и MadelineProto-сессия не открывается вовсе.
     | Делит ЕДИНУЮ сессию с telegram-support:sync / telegram-harvest:sync
     | через madeline-session-лок (никогда параллельно).
     */
    'telegram_story_stories' => (bool) env('TELEGRAM_STORY_STORIES', false),

    /*
     | Виза MG (ASK_BATCH_CONTENT_FACTORY_TELEGRAM_2026 §2.8): студенческие
     | медиа (story_posts source=homework) издаются сториз-лейном только
     | после утверждения правила анонимизации (blur/crop лиц и имён,
     | подписи без имён и CRM-данных). Default OFF — такие строки скипаются
     | с журналом, никогда не публикуются.
     */
    'telegram_story_student_media_visa' => (bool) env('TELEGRAM_STORY_STUDENT_MEDIA_VISA', false),

    /*
     | Гибридный кабинет R29 (H1481, Phase 1 chassis): job-named nav
     | (Сегодня / Календарь / Записи / Прогресс / Оплата и доступ / Помощь),
     | workspace-табы с hash-адресацией, лента «Сегодня» с homework-rework,
     | server-side recovery-state resolver (R29.2). ВЫКЛ по умолчанию —
     | deploy-рубильник R20: прод не меняется, пока CABINET_HYBRID=true
     | + config:cache после ревью. Пока OFF — старый layouts.student и
     | student.dashboard без hybrid-маршрутов (library/progress/access → 404).
     */
    'cabinet_hybrid' => (bool) env('CABINET_HYBRID', false),

    /*
     | Welcome-тур кабинета студента (H4463): Teachbase-подобная модалка-обзор
     | (7–9 слайдов по включённым флагам) на главной кабинета. Показ один раз
     | на браузер (localStorage cabinet_tour_v1), повтор — кнопка «Обзор
     | кабинета»; в режиме «войти как» (Impersonation) не рендерится вовсе.
     | Default ON — тур безобиден и скипается в один клик; CABINET_TOUR=false
     | гасит его без нового релиза (после правки .env — config:cache).
     */
    'cabinet_tour' => (bool) env('CABINET_TOUR', true),

    /*
     | Content engine Wave 2 (H1548): пилот авто-публикации социальных постов
     | (ВК-стена с прикреплённым клипом + зеркало в ТГ-канал), n8n-вебхук —
     | тот же паттерн, что monthly_schedule_webhook/clip_extract. Когда ВЫКЛ:
     | PublishSocialPostJob ранний возврат, ни одного реального поста. ВКЛ
     | требует живого n8n-пайплайна + VK wall/video скоупов (см. DEPLOY_QUEUE.md).
     */
    'content_auto_publish_pilot' => (bool) env('CONTENT_AUTO_PUBLISH_PILOT', false),

    /*
     | Content engine Wave 2 (H1548): разовая рассылка `email_blast`-кандидатов
     | подписчикам newsletter_subscribe (H324). Августовская активация —
     | зависит от живого SMTP (см. H1449/#504). Когда ВЫКЛ: SendContentOneShotMailJob
     | ранний возврат, писем не уходит.
     */
    'content_email_oneshot' => (bool) env('CONTENT_EMAIL_ONESHOT', false),

    /*
     | GetCourse-parity GC-A1 segment engine (H1637): saved named data-driven
     | filters (group/behavior/attendance/lead-status/debtor/UTM) over
     | students, foundation for future GC-A2/A3/A4. Rank 6 of the parity
     | ladder (docs/GETCOURSE_PARITY_PRODUCTION_SPEC_2026.md §2.2) — read-only
     | over ranks 1-5, never writes payments/access/lead/stage. ВЫКЛ по
     | умолчанию — deploy-рубильник: SegmentResource is hidden and
     | Segment::matchingStudentsQuery() returns an unconditionally-empty
     | query while OFF. Включение — MARKETING_SEGMENTS=true + config:cache.
     */
    'marketing_segments' => (bool) env('MARKETING_SEGMENTS', false),

    /*
     | GetCourse-паритет GC-C1 (H1641) + dozhim open-on-pending (H2102):
     | СДЕЛКИ — сущность Deal, канбан DealKanbanBoard, и PaymentDealBridgeObserver:
     |  (1) pending payable intent → open Deal on first stage (H2102);
     |  (2) paid/success sale → close open Deal or record won Deal (H1641).
     | Ранг 4 лестницы полномочий (docs/GETCOURSE_PARITY_PRODUCTION_SPEC_2026.md §2.2):
     | наблюдает денежное ядро и НИКОГДА его не авторизует — ни доступа, ни цены,
     | ни отмены платежа. Lead/LeadStage/LeadKanbanBoard (H451) не трогаются.
     | ВЫКЛ по умолчанию — deploy-рубильник: пока флаг OFF, доска не
     | регистрируется, мост ранний return (0 строк в deals). Prod-enable:
     | CRM_PIPELINE_BOARD=true + config:cache (human @DO after review).
     */
    'crm_pipeline_board' => (bool) env('CRM_PIPELINE_BOARD', false),

    /*
     | H3247 cluster 1: пробное занятие как Deal.kind=trial (бесплатный intro +
     | платный SKU tariff=trial). TrialBookingService, Zoom-сверка, черновик
     | FollowUpTask, бейдж «Пробник». ВЫКЛ по умолчанию. Не выдаёт доступ и не
     | пишет payments. Включение — CRM_TRIAL_BOOKING=true + config:cache
     | (human ops после staff smoke). Виджет записи — отдельный ключ ниже.
     */
    'crm_trial_booking' => (bool) env('CRM_TRIAL_BOOKING', false),

    /*
     | H3248 cluster 2: публичная кнопка «Записаться» на /widgets/schedule.
     | POST 404 пока OFF. Требует также crm_trial_booking. Не включать в
     | этом PR — только заготовка ключа, default false.
     */
    'crm_trial_widget_public' => (bool) env('CRM_TRIAL_WIDGET_PUBLIC', false),

    /*
     | H4818 (R2609-01): рунг-placement квиз (A0-C2) в trial-флоу — расширение
     | onramp-квиза (ShopController::start). GET/POST /rung-placement 404 пока
     | OFF. Пишет ТОЛЬКО deals.placement_rung через TrialBookingService — не
     | трогает payments/Tochka. ВЫКЛ по умолчанию. Включение —
     | FEATURE_F2_PLACEMENT_QUIZ=true + config:cache — @DECIDE MG (R2609-01
     | набор 20 пробных начинается только после явного решения человека).
     */
    'f2_placement_quiz' => (bool) env('FEATURE_F2_PLACEMENT_QUIZ', false),

    /*
     | Список ожидания (MG 31-08-2026, волна 3): голосование из кабинета.
     | Read-only фид /api/public/waitlist работает всегда; POST /vote 404,
     | пока OFF. Не включать в этом PR — только ключ, default false.
     */
    'waitlist_voting' => (bool) env('WAITLIST_VOTING', false),

    /*
     | Окна доступности ученика (RRULE + TZID): вкладка /dvaram/availability,
     | Filament-редактор куратора и OfferGate для новых офферов кабинета.
     | OFF по умолчанию — меняет доступ/офферы, включается только деплоем.
     */
    'availability_windows' => (bool) env('AVAILABILITY_WINDOWS_ENABLED', false),

    /*
     | Карточки открытых занятий в @samskrte_bot: фото + «✅ Я иду» + нижнее
     | меню, анонс / утро / ссылка Zoom (open-lessons:cards). В бот идут только
     | занятия с галочкой schedules.bot_card_enabled. OFF по умолчанию;
     | обкатка — OPEN_LESSON_CARDS_TEST_CHAT_IDS (config/open_lesson_cards.php).
     */
    'open_lesson_cards' => (bool) env('OPEN_LESSON_CARDS_ENABLED', false),

    /*
     | Ждун: автооткрытие оплаты при кворуме (votes >= min_payers) для
     | строки, привязанной к курсу: статус payment_open + включение тарифов
     | курса + сигнал куратору (OpenWaitlistPayment). Срабатывает сразу на
     | кворумном голосе и страховочно в waitlist:process. Для непривязанных
     | строк прогноз-гейт (waitlist:process) сохраняется. OFF — только
     | прежний путь: ручное открытие/ежедневный прогнозный прогон.
     */
    'waitlist_auto_payment' => (bool) env('WAITLIST_AUTO_PAYMENT', true),

    /*
     | Ждун: при автооткрытии оплаты (OpenWaitlistPayment) написать самим
     | голосовавшим «оплата открыта» в привязанные TG/VK кабинета
     | (ZhdunVoterNotifier), раз на строку. OFF — сигнал только куратору;
     | ручная кнопка «Сообщить голосовавшим» в админке работает при любом
     | значении. Default false — включается человеком на проде.
     */
    'waitlist_notify_voters' => (bool) env('WAITLIST_NOTIFY_VOTERS', false),

    /*
     | H5134 — «Избранное» (сердечки, MG 17-09-2026): личный список курсов +
     | сигнал направлений. Auth-only, отдельно от голоса ждуна; поверхности —
     | ждун, /k/{slug}, каталог; кабинет — секция «Избранное». OFF — эндпоинты
     | 404 и кнопки скрыты. Не включать в этом PR — только ключ, default false
     | (включается человеком на проде отдельным шагом, как H5066).
     */
    'course_favorites' => (bool) env('COURSE_FAVORITES', false),

    /*
     | Атрибуция возвратов по ссылке «Возврат за платёж №…» в зачёте докупки
     | (H1405 C2). Ветка целого блока в Tariff::upgradeRefundsForUser видит
     | только Расход-строки с покрывающим диапазоном блоков, а админ-форма
     | обнуляет start/end при выборе «Расход» — реальный возврат за половину
     | блока не уменьшал зачёт при докупке целого блока (школа теряла сумму
     | возврата второй раз). Когда ВКЛ: возврат, привязанный через
     | refund_of_payment_id к оплаченной половине покупаемого блока, тоже
     | уменьшает зачёт. ВЫКЛ по умолчанию — поведение байт-в-байт прежнее;
     | включение UPGRADE_CREDIT_REFUND_LINK=true + config:clear после ревью
     | финдира.
     */
    'upgrade_credit_refund_link' => (bool) env('UPGRADE_CREDIT_REFUND_LINK', false),

    /*
     | GetCourse-паритет GC-B1 rescope (H1642): авто-создание ОДНОЙ recurring
     | Zoom-встречи НА КУРС (никогда не на `Schedule`) — единый-ручной-поток
     | модель (`eda8059`, 27-06-2026) стоит, per-schedule авто-создание НЕ
     | возвращается (см. `docs/GETCOURSE_PARITY_PRODUCTION_SPEC_2026.md` §7 F1,
     | MG-руление 19-07-2026 → опция (b)). Триггер — первая генерация потока
     | занятий курса (`ScheduleGenerator::generate()`) для курса без
     | `zoom_meeting_id`; идемпотентно — повторная генерация встречу не дублирует.
     | ВЫКЛ по умолчанию — deploy-рубильник: пока флаг OFF,
     | `ScheduleGenerator` ведёт себя байт-в-байт как раньше (ссылка занятия
     | берётся из уже сохранённого `Course::zoom_link`, если он есть, иначе
     | пусто — как до этого хэндоффа), `ZoomService::createMeeting()` вызывается
     | только при ВКЛ. Включение — ZOOM_AUTO_CREATE=true + config:cache после
     | ревью (креды OAuth уже настроены, см. `services.zoom`).
     */
    'zoom_auto_create' => (bool) env('ZOOM_AUTO_CREATE', false),

    /*
     | GetCourse-паритет GC-C3 (H1836): ЗАДАЧИ МЕНЕДЖЕРУ по сделке —
     | FollowUpTask (тип/срок/факт закрытия) вместо пары полей
     | `leads.next_contact_at` + `leads.assigned_to`, плюс пятый бакет
     | «задачи на сегодня» в кокпите «Моя работа сегодня» (WorkQueueReport,
     | H221). Висит на Deal (GC-C1, H1641), не на Lead.
     |
     | ОТДЕЛЬНЫЙ флаг, а НЕ crm_reminders — сознательно (спека
     | docs/GETCOURSE_PARITY_PRODUCTION_SPEC_2026.md §7 F6): crm_reminders
     | гейтит команду leads:remind-followup, которая САМА ПИШЕТ людям;
     | переиспользование молча расширило бы смысл одного рубильника на две
     | разные по риску поверхности. Поведение leads:remind-followup этим
     | флагом не меняется ни в одну сторону.
     |
     | ВЫКЛ по умолчанию — deploy-рубильник: пока флаг OFF,
     | WorkQueueReport::followUpTasksDue() возвращает пустую коллекцию, а
     | пятая карточка кокпита не рендерится (таблица создаётся миграцией
     | всегда — она аддитивна и ни на что не влияет).
     | Включение — CRM_FOLLOW_UP_TASKS=true + config:cache.
     */
    'crm_follow_up_tasks' => (bool) env('CRM_FOLLOW_UP_TASKS', false),

    /*
     | Noboring dozhim Wave 1b (H2119): бакет «недожатые / open Deal старше N ч»
     | в WorkQueueReport + карточка кокпита. Сделки открывает H2102 open-on-pending
     | (тот же crm_pipeline_board); этот флаг только показывает очередь оператору.
     |
     | ВЫКЛ по умолчанию. Не пишет в payments/access. dozhim_drip (шаблоны/drip)
     | — отдельный флаг, не здесь.
     | Включение — DOZHIM_QUEUE=true + config:cache после ревью.
     */
    'dozhim_queue' => (bool) env('DOZHIM_QUEUE', false),

    /*
     | Noboring dozhim Wave 1b (H2059, IMPLEMENTATION H-B п.5): линейный дрип
     | по недожатым open Deal — day0/day3/day7 через уже существующий
     | Messaging (TG/VK/email), шаблоны категории MessageTemplate::CATEGORY_DOZHIM.
     | Независим от dozhim_queue (тот флаг — только видимость бакета оператору,
     | этот — реальная отправка клиенту).
     |
     | ВЫКЛ по умолчанию. Пока OFF — dozhim:drip не отправляет ни одного
     | сообщения (WorkQueueReport::agedOpenDeals() запрашивается, но письма/TG
     | не уходят). Включение — DOZHIM_DRIP=true + config:cache после ревью
     | (тексты 4 заготовок NF-таблицы + порядок day0/day3/day7).
     */
    'dozhim_drip' => (bool) env('DOZHIM_DRIP', false),

    /*
     | NOBORING дожим, операторская сводка (решение MG 24-08-2026, гибрид):
     | будни 10:00 Europe/Moscow — Telegram-сообщение владельцу очереди со
     | списком недожатых open Deal (WorkQueueReport::agedOpenDeals(), без гейта
     | dozhim_queue — видимость и доставка независимы, как у dozhim:drip).
     | Получатель: DOZHIM_OPERATOR_TG_CHAT_ID (числовой chat_id, сырой sendMessage
     | через основной бот) либо первый User роли manager с привязанным telegram_id.
     | Пустая очередь НЕ отправляет ничего (тишина = всё дожато).
     |
     | ВЫКЛ по умолчанию. Включение — DOZHIM_OPERATOR_NOTIFY=true + config:cache.
     */
    'dozhim_operator_notify' => (bool) env('DOZHIM_OPERATOR_NOTIFY', false),

    /*
     | H2186 / NOBORING Rate B: stamp Lead.converted_at on ordinary course paid path.
     | Deposit / trial / marathon already call markConverted always. Course checkout
     | historically did not (GETCOURSE_PARITY_PRODUCTION_SPEC §2.4) — Rate B on prod
     | is ~0% instrumentation gap, not true 0% lead→pay. When ON: processSuccessfulPayment
     | resolves lead (payment.lead_id or email match) and Lead::markConverted(); checkout
     | may also attach lead_id on create. Does not change money/access grant.
     |
     | ВЫКЛ по умолчанию — deploy-рубильник. Prod enable only after human review:
     | LEAD_CONVERTED_AT_ON_COURSE_PAID=true + config:cache. Never enable in this PR.
     */
    'lead_converted_at_on_course_paid' => (bool) env('LEAD_CONVERTED_AT_ON_COURSE_PAID', false),

    /*
     | Noboring dozhim Wave 1 H-C (H2060): student.access ("Оплата и доступ")
     | debt cards gain amount + FAQ payment link + curator contact + installment
     | CTA copy. Pure presentation on top of the already-existing
     | DebtPaymentResolver options and RecoveryStateResolver state — no new
     | payment path, no PaymentObserver/grant change.
     |
     | ВЫКЛ по умолчанию. Пока OFF, student.access рендерится ровно как раньше
     | (без блока amount/FAQ/куратор/рассрочка). Включение —
     | PAYMENT_RECOVERY_CTA=true + config:cache после ревью.
     */
    'payment_recovery_cta' => (bool) env('PAYMENT_RECOVERY_CTA', false),

    /*
     | Hybrid cabinet «Оплата и доступ» (student.access) debt self-service:
     | «Внести платёж» / «Погасить всё» рендерятся POST-формами (раньше голая
     | ссылка на POST-роут давала 405 — тот же класс, что чинили на hybrid
     | «Сегодня»), плюс блок «Перенести дату» (один раз, ≤14 дней), который до
     | этого жил только в классической вкладке «Мои долги». Роуты и сервисы не
     | меняются — раскрывается уже существующий DebtPaymentResolver.
     |
     | ВЫКЛ по умолчанию: пока OFF, student.access рендерится ровно как раньше
     | (голые ссылки, без переноса даты). Включение — HYBRID_ACCESS_DEBT_ACTIONS=true
     | + config:cache после ревью.
     */
    'hybrid_access_debt_actions' => (bool) env('HYBRID_ACCESS_DEBT_ACTIONS', false),

    /*
     | 23-12-2026 — самостоятельная отсрочка по плоскому долгу «не продлил»
     | (без активного/просроченного обещания): в карточке долга появляется
     | «Отсрочить платёж» — студент выбирает дату в пределах 14 дней, и
     | создаётся одиночное PaymentPromise на сумму долга (статус active).
     | Это только дата оплаты: доступ НЕ открывается (для него нужно
     | отдельное «Открыть доступ под обещание» куратором). Один раз на долг —
     | созданное обещание помечается student_rescheduled_at, поэтому
     | «Перенести дату» по нему уже не показывается.
     |
     | ВЫКЛ по умолчанию: ни формы, ни приёма POST (404). Включение —
     | STUDENT_SELF_DEFERRAL=true + config:cache.
     */
    'student_self_deferral' => (bool) env('STUDENT_SELF_DEFERRAL', false),

    /*
     | Поблочная оплата долга в гибридном кабинете (30-09-2026). Должник по
     | нескольким блокам видел в «Продолжить» только «Оплатить блоки» (всё
     | разом), а на «Оплата и доступ» у поблочного долга не было ни одной
     | кнопки. Под флагом: на «Оплата и доступ» — «Оплатить все блоки» + кнопка
     | на каждый блок (штатный чекаут тарифа block_N из DebtPaymentResolver),
     | на главной — ссылка «Оплатить по одному блоку». Новый платёжный путь не
     | вводится: PaymentObserver/grantAccess, тарифы и pay-bundle не тронуты.
     |
     | ВЫКЛ по умолчанию (денежный контур). Пока OFF, кабинет рендерится как
     | раньше. Включение — DEBT_PAY_PER_BLOCK=true + config:cache.
     */
    'debt_pay_per_block' => (bool) env('DEBT_PAY_PER_BLOCK', false),

    /*
     | Ссылка на оплату конкретного блока в ответах поддержки (30-09-2026).
     | Шаблоны бота лички и хелпдеска рендерились без курса: «Оплатить курс «»
     | … /login». Под флагом {course}/{block}/{pay_link} берутся из долга
     | студента (SupportPayLinkResolver): номер блока из сообщения → чекаут
     | этого block_N, иначе «Оплата и доступ». Напоминания должникам,
     | реактивация и дожим не затронуты. Платёжный путь прежний.
     |
     | ВЫКЛ по умолчанию (денежный контур). Включение —
     | SUPPORT_BLOCK_PAY_LINK=true + config:cache.
     */
    'support_block_pay_link' => (bool) env('SUPPORT_BLOCK_PAY_LINK', false),

    /*
     | Access self-service Phase 1 (H2386): "Почему закрыто?" diagnostics on locked
     | lessons + profile access summary + POST materialize paid block keys via
     | BlockAccessMaterializer. Read-only diagnostics; materialize only expands
     | access-only sibling payment rows (amount 0), no new money path.
     |
     | ВЫКЛ по умолчанию. OFF → no diagnostics UI, materialize route 404.
     | Включение — ACCESS_SELF_SERVICE=true + config:cache после ревью.
     */
    'access_self_service' => (bool) env('ACCESS_SELF_SERVICE', false),

    /*
     | Cabinet skill-drill strip (H1680, Wave 2 online games): a /dvaram/skill-drills
     | page linking to short /lila drills — DISTINCT from the FSRS review loop
     | (srs.enabled, /dvaram/koloda) and orthogonal to it. Когда ВЫКЛ (по умолчанию):
     | route not registered (404) and the nav entry is hidden. ВЫКЛ по умолчанию —
     | Architecture §5: "any cabinet/SRS surfacing remains OFF by default".
     | Включение — GAMES_SKILL_DRILLS=true + config:cache после ревью.
     */
    'games_skill_drills' => (bool) env('GAMES_SKILL_DRILLS', false),

    /*
     | Tochka multi-mode recurring billing (H2026 Phase 0 scaffold).
     | Master OFF by default: no subscription create/charge/webhook side-effects.
     | Modes allow-list (comma-separated in env): per_course, consolidated, club,
     | installment, multi_month. Phase 1+ only enables paths after human prod enable.
     | Docs: docs/ARCHITECTURE_TOCHKA_RECURRING_BILLING_MODES_2026.md
     | Enable: TOCHKA_RECURRING_ENABLED=true + config:cache (money PR, human only).
     */
    'tochka_recurring' => (bool) env('TOCHKA_RECURRING_ENABLED', false),

    /*
     | Comma-separated mode allow-list when tochka_recurring is ON.
     | Default: per_course,club,installment (A, D, E first-wave; B/C opt-in later).
     */
    'tochka_recurring_modes' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TOCHKA_RECURRING_MODES', 'per_course,club,installment'))
    ))),

    /*
     | H2166 — Nalopākhyāna Mode-A subscription checkout radio kill-switch.
     | Nala launches on the existing one-shot checkout (ARCHITECTURE_NALOPAKHYANA_
     | SUBHASHITA_COURSES_2026.md §4); this flag ONLY gates whether the (inert,
     | disabled) "auto-pay monthly" radio renders on the Nala checkout page.
     | Deliberately SEPARATE from the master `tochka_recurring` switch above — a
     | human sets this true only after Systema-Sanscriticum#998 (Tochka
     | subscriptions product) is confirmed live AND a sandbox charge has been
     | proven; other courses/modes may enable `tochka_recurring` independently
     | without this flag moving. Even when both this AND `tochka_recurring` are
     | ON, the radio option itself stays disabled in the DOM — H2026 Phase 1
     | (TochkaPaymentService::createSubscriptionWithReceipt) is a separate,
     | not-yet-built handoff. ВЫКЛ по умолчанию — deploy-рубильник.
     | Enable: NALA_SUBSCRIPTIONS_LIVE=true + config:cache (human only, money PR).
     */
    'nala_subscriptions_live' => (bool) env('NALA_SUBSCRIPTIONS_LIVE', false),

    /*
     | Режим просмотра за пользователя — «войти как» (H1947 / H3219). Когда ВКЛ,
     | СУПЕР-АДМИН (и только он) может из карточки пользователя открыть кабинет
     | студента, панель куратора или панель преподавателя, не меняя users.role
     | и не зная чужого пароля: сессия переключается на целевого пользователя,
     | сверху висит несъёмная плашка «выйти из режима», старт и стоп пишутся в
     | impersonation_audits.
     |
     | ВЫКЛ по умолчанию — deploy-рубильник: пока флаг OFF, действия в
     | UserResource скрыты, маршруты /impersonate/* отвечают 404, а уже открытый
     | режим принудительно закрывается на первом же запросе (fail-closed).
     | Включение — STAFF_IMPERSONATION=true + config:cache после ревью.
     |
     | Денежные/выдающие доступ записи в режиме ЗАПРЕЩЕНЫ всегда (403), список
     | закрытых маршрутов — в config/impersonation.php. Никогда не расширять
     | этот флаг на обычного admin: только super_admin.
     */
    'staff_impersonation' => (bool) env('STAFF_IMPERSONATION', false),

    /*
     | Доступ персонала ко всему архиву (решение владельца 17-12-2026): при
     | включении super_admin и admin открывают в кабинете любой активный курс
     | без членства в группе и любой его урок без оплат и грантов — страница
     | курса, плеер, запись, стенограмма, API кабинета, «отметить пройденным»,
     | заметка, сдача ДЗ, список курсов в кабинете и «Библиотеке». Будущие курсы
     | и уроки подпадают сами. Один источник правды —
     | App\Services\Access\StaffArchiveAccess; пин — StaffArchiveAccessTest.
     |
     | ВЫКЛ по умолчанию — деплой-рубильник: пока OFF, поведение как раньше
     | (группы + оплаты + гранты). Включение — STAFF_ARCHIVE_ACCESS=true
     | + config:cache.
     |
     | Флаг не пишет оплат и грантов: getUserUnlockedTariffs() остаётся правдой о
     | платежах, ключ 'full' подставляется только в гейтах просмотра. Выключенный
     | курс (is_active=false) по-прежнему закрыт на странице курса и в списках
     | кабинета; уроки без курса не открываются никому. Роли не расширяет:
     | manager / accountant / teacher остаются при своих правах.
     */
    'staff_archive_access' => (bool) env('STAFF_ARCHIVE_ACCESS', false),

    /*
     | PayPal Subscriptions API (H2027) — auto-bill for diaspora, separate from
     | manual claim (PAYPAL_CLAIM_ENABLED). Default OFF: route returns 404 and
     | no Product/Plan/Subscription calls. Prod enable is human @DO only after
     | Business account can sell Subscriptions. See
     | docs/ARCHITECTURE_PAYPAL_SUBSCRIPTIONS_2026.md
     */
    'paypal_subscriptions' => (bool) env('PAYPAL_SUBSCRIPTIONS_ENABLED', false),

    /*
     | «Старт чтения» — Akro-style 5-week paid cohort pilot (H2105, D11: per-cohort
     | entitlement, NEVER a global SRS_ENABLED=true flip). No new money system:
     | the cohort is an ordinary Course+Tariff sold through the existing generic
     | checkout (ShopController/CheckoutController/PaymentController) and unlocked
     | by the existing PaymentObserver::grantAccess() course_group pivot — see
     | App\Support\StartChteniyaCohort. This flag ONLY gates the cohort
     | *entitlement* helper (used by sibling handoffs H2106/H2110/H2111 to unlock
     | multi-pack reader routes / cohort SRS deck): while OFF, a paid student is
     | still enrolled in the course normally, but StartChteniyaCohort::hasEntitlement()
     | returns false — a deploy-inert kill-switch before the pilot launches.
     | Course/Tariff/Group price and dates are human ops (Filament), never invented
     | here — see docs/PLAN_AKRO_START_CHTENIYA_2026.md D6.
     | Включение: START_CHTENIYA_COHORT_ENABLED=true + config:cache after ops has
     | created the Course/Tariff/Group rows.
     */
    'start_chteniya_cohort' => (bool) env('START_CHTENIYA_COHORT_ENABLED', false),

    /*
     | GC-C2 — «Продажи по менеджеру» (H2058 residual /
     | docs/GETCOURSE_PARITY_PRODUCTION_SPEC_2026.md §4). F5 RULED 02-08-2026
     | (MG): (a) join = payments.created_by_user_id (кто создал строку платежа —
     | blame-колонка), НЕ leads.assigned_to/deals.assigned_to (near-empty by
     | construction — заполняется только на deposit/trial/marathon, а deposit/
     | trial как раз исключены из знаменателя заказов); (b) видимость —
     | super_admin/admin/accountant видят все строки, manager — только свои
     | (created_by_user_id = auth id). Отдельная страница ManagerSalesReport,
     | СУЩЕСТВУЮЩИЙ OrderPaymentConversion (RoleGate::finance()) не расширяется.
     | Самостоятельные покупки/webhook-заказы остаются created_by_user_id=NULL —
     | это by-design «Без менеджера», не баг; заполнение колонки — дисциплина
     | продаж (менеджер создаёт/фиксирует платёж в админке), а не эта задача.
     | ВЫКЛ по умолчанию — deploy-рубильник: пока флаг OFF, страница не
     | регистрируется и недоступна (canAccess false) даже для admin.
     */
    'manager_sales_report' => (bool) env('MANAGER_SALES_REPORT', false),

    /*
     |--------------------------------------------------------------------------
     | Библиотека курса (фаза 1 — реестр ссылок)
     |--------------------------------------------------------------------------
     |
     | Преподаватель выкладывает ссылку на PDF, она становится строкой в
     | библиотеке курса. Файл НЕ забираем: рост хранилища нулевой — это
     | осознанный выбор, потому что вложения уроков уже основной источник
     | роста storage/app, а он целиком уходит в недельный бэкап.
     |
     | Фаза 2 (опциональное зеркалирование с лимитом размера) добавит
     | disk/path/size/sha256 — до тех пор их нет намеренно.
     |
     | Внешние ссылки гниют, поэтому строки публикуются вручную
     | (is_visible=false по умолчанию), а страница честно предупреждает
     | студента, что файл лежит не у нас.
     |
     | Выключено — маршрут /c/{slug}/library отдаёт 404. Админка при этом
     | работает независимо от флага: куратор может заранее собрать полку.
     */
    'course_library' => (bool) env('COURSE_LIBRARY', false),

    /*
     | Native VisualDCS learner surfaces (H2482). Three independent flags so one
     | surface can roll back without taking the other two down. All default OFF:
     | routes 404 and the cabinet nav entry stays hidden until a human flips
     | VISUALDCS_VERB / VISUALDCS_NOMINAL / VISUALDCS_PASSAGE after the 7-day
     | baseline. Does not change prices, Payment qualification or identity.
     */
    'visualdcs_verb' => (bool) env('VISUALDCS_VERB', false),
    'visualdcs_nominal' => (bool) env('VISUALDCS_NOMINAL', false),
    'visualdcs_passage' => (bool) env('VISUALDCS_PASSAGE', false),

    /*
      |--------------------------------------------------------------------------
      | Мульти-персона ИИ-куратора (H3520). OFF: persona(любой ключ) возвращает
      | дефолтный контракт FAQ-куратора байт-в-байт. Включать только вместе с
      | содержаниями новых персон (config/bot_personas.php) — решение MG.
      |--------------------------------------------------------------------------
      */
    'bot_multi_persona' => (bool) env('BOT_MULTI_PERSONA', false),

    /*
     |--------------------------------------------------------------------------
     | Членство: «Клуб» и бесплатный уровень «Свободный» (H2644, запуск 01-09-2026)
     |--------------------------------------------------------------------------
     |
     | Три НЕЗАВИСИМЫХ флага, все ВЫКЛЮЧЕНЫ: контур денег, поэтому миграция
     | deploy-инертна, а включение — отдельный ops-шаг человека, не деплой.
     | Пока флаги OFF: период членства не заводится на оплате, клубное право
     | не подмешивается ни в один гейт доступа, страница отказа от продления
     | отдаёт 404, а обе команды печатают отчёт и ничего не пишут.
     |
     | Порядок включения на 01-09: club_membership → membership_cancellation →
     | membership_free_tier. Бесплатный уровень последний намеренно: он выдаёт
     | гранты 350 уснувшим плательщикам (D6 = вариант «а»), и включать его стоит,
     | когда клубный контур уже проверен на живых оплатах.
     |
     | ВНИМАНИЕ: club_membership без заведённого в Filament курса-членства
     | (slug из config/membership.php) — тоже no-op, но МОЛЧАЛИВЫЙ. Проверять
     | командой `membership:rehearse` до объявления запуска.
     */
    'club_membership' => (bool) env('CLUB_MEMBERSHIP', false),

    /*
     | H8790 — утверждённое трёхплановое предложение кабинета 03-12-2026:
     | Чандала (free) / Шикша (club) / Арий (top), сроки 1/3/12 мес по полному
     | месячному тарифу. ВЫКЛЮЧЕН по умолчанию: пока флаг OFF, витрина /klub
     | остаётся 4-карточной, расчёт цены идёт по membership.tiers/terms, а
     | гейтованные поверхности не объявляются. Включение — MEMBERSHIP_THREE_TIER_OFFER=true
     | (+ config:cache) и только после человеческого rollout-чеклиста.
     */
    'membership_three_tier_offer' => (bool) env('MEMBERSHIP_THREE_TIER_OFFER', false),

    /*
     | H8790 rollback safety: отдельный рубильник ПОВЕРХНОСТЕЙ трёх планов.
     | Штатная остановка продажи — membership_three_tier_sales=false; этот
     | флаг (default OFF) позволяет явно оставить поверхности включёнными,
     | не трогая уже выданные права.
     */
    'membership_three_tier_surfaces' => (bool) env('MEMBERSHIP_THREE_TIER_SURFACES', false),

    /*
     | H8790 stop-sales switch: false останавливает только продажу (чекаут и
     | CTA витрины), НЕ трогая offer/access flags и уже выданные права.
     | Дефолт true — сам контур всё равно закрыт membership_three_tier_offer.
     */
    'membership_three_tier_sales' => (bool) env('MEMBERSHIP_THREE_TIER_SALES', true),

    // H8245: B2B-оплата «за группу целиком» — юрлицо/студия платит за всех учеников
    // группы одним платежом (Адара → курс 463 «Грамматика по Кочергиной»).
    // OFF (дефолт): b2b_group-платёж — чисто денежная строка, поведение живого
    // контура прежнее. ON: ученики группы с оплаченным b2b_group-платежом получают
    // виртуальные ключи доступа (B2bGroupEntitlement), блок-калькулятор атрибутирует
    // платёж группе по payments.group_id, должники не считают покрытых учеников.
    'b2b_group_payment' => (bool) env('B2B_GROUP_PAYMENT', false),

    // H8250: B2B-напоминания плательщику (после последнего урока покрытого
    // блока — ровно одно напоминание оплатить следующий блок). Собственный
    // выключатель лейна поверх b2b_group_payment: напоминания не активируются
    // молча вместе с b2b-контуром, только явным переворотом (DEPLOY_QUEUE).
    'b2b_payer_reminders' => (bool) env('B2B_PAYER_REMINDERS', false),

    // Смешанная группа под B2B-оплатой: отметка «платит сам» на членстве ученика
    // (group_user.b2b_self_pay). OFF (дефолт): отметка игнорируется, групповой
    // платёж покрывает всех членов группы. ON (только поверх b2b_group_payment):
    // отмеченному b2b_group-платёж не даёт виртуальных ключей и не снимает его
    // из должников — доступ только по собственным платежам.
    'b2b_group_self_pay' => (bool) env('B2B_GROUP_SELF_PAY', false),

    // B2B-оплата за группу: «открыть доступ до оплаты» (payments.access_while_pending).
    // OFF (дефолт): групповой платёж даёт доступ только в статусе «Оплачено».
    // ON (только поверх b2b_group_payment): b2b_group-платёж в статусе pending с
    // отметкой уже открывает ученикам группы свои блоки и снимает их из должников.
    // Выручка/ЗП считают платёж только после «Оплачено».
    'b2b_group_pending_access' => (bool) env('B2B_GROUP_PENDING_ACCESS', false),
    // H2744 staged rollout. Tier interpretation is dark until legacy rows and
    // tariffs have been explicitly classified by membership:classify-tiers.
    'membership_tiered' => (bool) env('MEMBERSHIP_TIERED', false),
    'membership_advanced_features' => (bool) env('MEMBERSHIP_ADVANCED_FEATURES', false),
    // Separate 01-10 go/no-go. OFF caps Top rows at Club capabilities and hides checkout.
    'membership_top' => (bool) env('MEMBERSHIP_TOP', false),
    // H4832: поверхность «Преподавательский глоссарий» тира Top (5 000 ₽/мес).
    // Dark до включения MG: OFF = 404 даже для Top-члена. Данные кладёт
    // teaching-glossary:import из зарегистрированного агрегата.
    'teaching_glossary' => (bool) env('TEACHING_GLOSSARY', false),
    'membership_recording_shadow' => (bool) env('MEMBERSHIP_RECORDING_SHADOW', false),
    'membership_recording_pilot' => (bool) env('MEMBERSHIP_RECORDING_PILOT', false),
    'membership_recording_enforce' => (bool) env('MEMBERSHIP_RECORDING_ENFORCE', false),
    'membership_free_tier' => (bool) env('MEMBERSHIP_FREE_TIER', false),
    'membership_cancellation' => (bool) env('MEMBERSHIP_CANCELLATION', false),
    // H2745: one canonical commercial feed, two host-specific renderings.
    'membership_public_feed' => (bool) env('MEMBERSHIP_PUBLIC_FEED', false),
    // H2745: authenticated, payment-derived archive offers; all dark by default.
    'membership_private_archives' => (bool) env('MEMBERSHIP_PRIVATE_ARCHIVES', false),
    // H2745: append-only funnel dimensions (tier/term/source/course/feature).
    'membership_funnel_analytics' => (bool) env('MEMBERSHIP_FUNNEL_ANALYTICS', false),
    // H3648: Club/Top grant club-stream / club-efir recordings only; course-lesson
    // recordings stay on the course-purchase path. Default OFF = H2744 D10 predicate
    // unchanged. Enable: MEMBERSHIP_CLUB_STREAMS_ONLY=true + config:cache (human ops).
    'membership_club_streams_only' => (bool) env('MEMBERSHIP_CLUB_STREAMS_ONLY', false),

    /*
     | H3916: подписка «в записи» (ратифицировано MG 06-09-2026, сетка A
     | 20 000/35 000/5 500). OFF = лендинг /podpiska-zapisi отвечает 404 и
     | тарифы сетки не показываются. Включение — deploy-рубильник
     | RECORD_SUBSCRIPTION=true + config:cache (human ops, после установки
     | тарифов командой membership:install-subscription-tariffs).
     */
    'recorded_subscription' => (bool) env('RECORD_SUBSCRIPTION', false),

    /*
     | Guest email+password /register → Free-tier of the club (H3643, self-serve
     | wave B2). Default OFF: GET/POST /register 404. When ON, creates a user,
     | grants MembershipTier::Free via FreeTierLessonGranter::grantSignupFor
     | (ClubMembership, zero payments), seeds the persistent club-free SRS deck.
     | Enable: GUEST_REGISTRATION_ENABLED=true + config:cache. Human ops only —
     | this PR must not flip prod .env on .92.
     */
    'guest_registration' => (bool) env('GUEST_REGISTRATION_ENABLED', false),

    /*
     | H5823: последовательность напоминаний о продлении членства
     | (membership:renewal-reminders). Default OFF: слот планировщика всегда
     | зарегистрирован (audit spec 7), но команда с флагом OFF печатает отчёт
     | и НИЧЕГО не шлёт — даже с --send. Включение: MEMBERSHIP_RENEWAL_REMINDERS=true
     | + config:cache на .92 — отдельный ops-шаг, не этот PR.
     */
    'membership_renewal_reminders' => (bool) env('MEMBERSHIP_RENEWAL_REMINDERS', false),

    /*
     | Grammar Lab explorer (H2493 / G2). Import and tables are additive;
     | this flag gates every public/cabinet route and payload. Default OFF:
     | /grammar-lab and /dvaram/grammar-lab 404 until a human flips
     | GRAMMAR_LAB=true + config:cache. Does not create payments or flip
     | a subscription. Semantic retrieval is a second flag.
     */
    'grammar_lab' => (bool) env('GRAMMAR_LAB', false),

    /*
     | Offline hybrid (BM25 + local embedding) for Grammar Lab search.
     | Stays OFF until G1 semantic_ready=true AND frozen Recall@5 ≥ 0.85.
     | Flag OFF leaves lexical BM25 live. Never substitutes a paid API.
     */
    'grammar_lab_semantic' => (bool) env('GRAMMAR_LAB_SEMANTIC', false),

    /*
     | Grammar Lab 5–10-student consented pilot (H2495 / G4). Default OFF.
     | Consent routes 404 until a human flips GRAMMAR_LAB_PILOT=true.
     | Does not charge, activate subscriptions, or invite a cohort.
     */
    'grammar_lab_pilot' => (bool) env('GRAMMAR_LAB_PILOT', false),

    /*
     | Hindi programme playlist (H2441): one ordered list of owned Hindi
     | lessons across course shells (category `hindi` + H2333 predecessor).
     | Default OFF — route /dvaram/programme/hindi 404s, nav/card stay hidden.
     | Does not grant access, merge courses, or depend on CABINET_HYBRID.
     | Enable: HINDI_PROGRAMME_PLAYLIST=true + config:cache.
     */
    'hindi_programme_playlist' => (bool) env('HINDI_PROGRAMME_PLAYLIST', false),

    /*
     | Hindi transcript drills (H2443): cloze / translate / vocab pick from
     | Lesson.transcript_file. Default OFF — route /c/{slug}/u/{id}/drills 404s.
     | Does not grant access; reuses H2441 playlist unlock rules. No LLM.
     | Enable: HINDI_TRANSCRIPT_DRILLS=true + config:cache.
     */
    'hindi_transcript_drills' => (bool) env('HINDI_TRANSCRIPT_DRILLS', false),

    /*
     | Student-visible drills from YouTube re-ASR (metadata.source =
     | deepgram-nova-3). Default OFF — Hindi teachers still preview via
     | teachesHindi(); students keep Zoom/n8n transcripts (no source) and
     | attachment drills. Enable only after the Hindi teacher says the
     | YouTube cards are usable: HINDI_YOUTUBE_NOVA3_DRILLS=true + config:cache.
     */
    'hindi_youtube_nova3_drills' => (bool) env('HINDI_YOUTUBE_NOVA3_DRILLS', false),

    /*
     | Hindi attachment drills (H2444): cloze / translate from files already
     | on the lesson (attachments + teacher homework files). txt/md/docx
     | extract; PDF only if a sibling .txt exists. Default OFF.
     | Does not grant access, scrape Telegram, or OCR.
     | Enable: HINDI_ATTACHMENT_DRILLS=true + config:cache.
     */
    'hindi_attachment_drills' => (bool) env('HINDI_ATTACHMENT_DRILLS', false),

    /*
     | Private «Мой хинди» SRS deck (H2445). Default OFF — «в колоду» on
     | playlist/drills 404s. Does not grant access, does not write the public
     | Hindi Core deck, and does not flip srs.enabled. Review stays on
     | /dvaram/koloda/my-hindi when SRS is already on.
     | Enable: HINDI_MY_SRS_DECK=true + config:cache.
     */
    'hindi_my_srs_deck' => (bool) env('HINDI_MY_SRS_DECK', false),

    /*
     | Curated Hindi study-chat practice (H2446). Default OFF — route
     | /dvaram/programme/hindi/chat-practice 404s. Reads committed JSON
     | only; never calls Telegram / Madeline. Privacy gate drops PII rows.
     | Does not grant access. Enable: HINDI_TG_CURATED_PRACTICE=true +
     | config:cache.
     */
    'hindi_tg_curated_practice' => (bool) env('HINDI_TG_CURATED_PRACTICE', false),

    /*
     | Kostina Hindi module dictionaries → student drills (H3206).
     | Default OFF — /dvaram/programme/hindi/vocab 404s. Hindi teachers
     | still preview. Enable: HINDI_DICTIONARY_DRILLS=true + config:cache.
     | Does not grant access. Does not turn transcript/attachment drills on.
     */
    'hindi_dictionary_drills' => (bool) env('HINDI_DICTIONARY_DRILLS', false),

    /*
     | Literal-Jivo Wave 4+ (H2486). All default OFF. Packet:
     | docs/PACKET_JIVO_TELEPHONY_PROVIDER_ROUTING_GATE_2026.md
     | Thresholds: config/telephony.php. No purchase, number, call or
     | recording in this pass. Do not flip without the packet's gates.
     */
    'telephony_callback_request' => (bool) env('TELEPHONY_CALLBACK_REQUEST', false),
    'telephony_pstn' => (bool) env('TELEPHONY_PSTN', false),
    'telephony_recording' => (bool) env('TELEPHONY_RECORDING', false),
    'support_departments' => (bool) env('SUPPORT_DEPARTMENTS', false),
    'support_capacity_routing' => (bool) env('SUPPORT_CAPACITY_ROUTING', false),

    /*
     | H2762 R12 — next-step strip on ONE Kochergina catalog card.
     | «После этого → Бюлер / тексты / рецитация». Default OFF. Isolated:
     | other cards unchanged. Stop: n too small or layout break → hide.
     | Rollback: CATALOG_NEXT_STEP=false. Not a revenue claim.
     */
    'catalog_next_step' => (bool) env('CATALOG_NEXT_STEP', false),

    /*
     | H2762 R15 — CTA label A/B on the same Kochergina course page only.
     | One variable: «Смотреть пробный урок» vs «Записаться». Default OFF.
     | After 30 days, if n is too thin → DEFER, do not ship a winner.
     | Rollback: FLAGSHIP_CTA_AB=false restores the previous string.
     */
    'flagship_cta_ab' => (bool) env('FLAGSHIP_CTA_AB', false),

    /*
     | Подарочные сертификаты (H3334): тариф «в подарок» + одноразовый код
     | активации поверх существующей тарифной модели. Деньги — обычный разовый
     | чекаут (payments.tariff='gift'), доступ покупателю не открывается; после
     | оплаты выпускается сертификат с sha256-хэшем кода, получатель активирует
     | его на /gift/activate — и получает доступ штатным PaymentObserver-контуром.
     |
     | ВЫКЛ по умолчанию — deploy-рубильник money-контура: пока флаг OFF,
     | /gift/* отдают 404, кнопка «Подарить» на чекауте скрыта, параметр
     | gift=1 игнорируется полностью (поведение байт-в-байт прежнее). Включение
     | — осознанный шаг человека: GIFT_CERTIFICATES=true + config:cache ПОСЛЕ
     | репетиции `gift-certificates:rehearse` и ревью цен номиналов (money row MG:
     | цена подарка = цена underlying-тарифа; отдельные подарочные ценники —
     | только через решение MG). Анти-срочность: никаких дедлайн-механик.
     */
    'gift_certificates' => (bool) env('GIFT_CERTIFICATES', false),

    /*
     | H3231 (Wave 3, agent-ops overlay): bounded student agent — ровно три
     | job'а (homework hint / dictionary lookup / cabinet FAQ), жёсткий
     | allow-list инструментов в StudentAgentService, НЕ свободный чат с
     | куратором. Шаблон/БД-поиск/H2448-ретривер побеждают LLM (тот же
     | порядок, что у support_answer_suggester); LLM-фолбэк только для
     | homework_hint и только по названию урока — тело работы, файлы и
     | Telegram DM никогда не уходят в LLM. cabinet_faq требует ВКЛЮЧЁННОГО
     | faq_rag_suggester — второго нерегулируемого пути в него это не
      | открывает. ВЫКЛ по умолчанию — deploy-рубильник: пока OFF,
      | POST /dvaram/agent отдаёт 404 байт-в-байт как раньше (маршрута не
      | существовало). H5193: даже при ON маршрут отвечает только платным
      | членам клуба (StudentAgentAccess: действующий период с уровнем Basic
      | и выше; Free-грант / без периода — 403), поэтому включение безопасно.
      | Включение — осознанный шаг человека:
      | STUDENT_AGENT_ENABLED=true + config:cache после ревью.
     */
    'student_agent' => (bool) env('STUDENT_AGENT_ENABLED', false),

    /*
     | H3xxx — near-duplicate email guard at checkout signup (resolveUser()).
     | Exact-email dedup (User::normalizeEmail) already refuses a second
     | account for the SAME email; this catches a near-miss (typo'd domain —
     | .con/.com, gmial/gmail, extra/missing char) that slips through as a
     | genuinely new account, splitting one student's payments/access across
     | two logins. Default OFF: never blocks checkout, only pings curators
     | (NearDuplicateEmailDetector + CuratorNotifier::possibleDuplicateAccount)
     | so a human can merge before it turns into a "why can't I see my paid
     | block" ticket. Incident: Долгополова Анастасия, 2026-08-18 (block_1
     | paid twice under anastasiadolgopolova25@gmail.com vs ...gmail.con).
     */
    'checkout_near_duplicate_email_guard' => (bool) env('CHECKOUT_NEAR_DUPLICATE_EMAIL_GUARD', false),

    /*
     | H3693 — referral CTA at three student-owned loyalty moments:
     | homework accepted, student certificate list, dashboard course-complete.
     | Reuses student/partials/referral.blade.php (H1294). Default OFF:
     | merge is prod-inert; the existing cabinet include stays as it is.
     | Do not put this invite on public /verify. partner.enabled stays OFF.
     | Enable: REFERRAL_LOYALTY_CTA=true + php artisan config:cache.
     */
    'referral_loyalty_cta' => (bool) env('REFERRAL_LOYALTY_CTA', false),

    /*
     | H3764 (O2 + C4) — страница «Активация и завершаемость»: воронка
     | активации по месячным когортам (оплатил → вошёл → открыл урок → сдал
     | домашнюю, плюс медиана TTFL) и завершаемость по курсу/потоку (порог
     | пройденных уроков + выданные сертификаты). Только чтение: страница
     | ничего не пишет и денег не трогает. Доступ — RoleGate::accounting().
     |
     | ВЫКЛ по умолчанию: пока флаг OFF, пункт меню не появляется, а /admin/
     | activation-completion-metrics отдаёт 403 — влитие прод-инертно.
     | Включение — осознанный шаг человека: ACTIVATION_COMPLETION_METRICS=true
     | + php artisan config:cache, ПОСЛЕ сверки знаменателей на проде (числа
     | считаются из живой БД, кэша снимков нет). Пороги — не здесь, а в
     | config/activation_metrics.php.
     */
    'activation_completion_metrics' => (bool) env('ACTIVATION_COMPLETION_METRICS', false),

    /*
     | H3821 — published fixed EUR/USD PayPal price list (PaypalForeignPriceService),
     | replacing the ad hoc per-transaction manual quoting that H3819's reconciliation
     | found varying 0-18% for the identical RUB tariff. ВЫКЛ по умолчанию: пока флаг
     | OFF, PaypalClaimController::show() продолжает читать
     | services.paypal.foreign_block_prices как раньше, и месячный refresh-cron
     | (paypal:refresh-foreign-prices в Kernel) не запускается. Включение —
     | PAYPAL_FIXED_PRICE_LIST_ENABLED=true + php artisan config:cache, ПОСЛЕ
     | ручного прогона `php artisan paypal:refresh-foreign-prices --dry-run` и
     | сверки чисел человеком.
     */
    'paypal_fixed_price_list' => (bool) env('PAYPAL_FIXED_PRICE_LIST_ENABLED', false),

    /*
     | H3915 — Exit-опрос на авто-триггер «завершение курса». Когда курсу
     | выставляют is_completed (.CourseResource → «Курс завершён»), кураторский
     | чат получает задачу с ГОТОВЫМИ черновиками для ЛИЧНОЙ отправки каждому
     | из когорты «спросил цену → оплаты нет» этого курса (правило
     | ACQUISITION_SURVEY_INSTRUMENTS_2026H2: отправляет куратор лично каждому,
     | НЕ рассылкой). Система сама студентам НЕ пишет — только уведомление
     | куратору; включать осознанно: EXIT_SURVEY_AUTO_TRIGGER=true +
     | php artisan config:cache. Дедуп — courses.exit_survey_triggered_at;
     | ручной/догоняющий прогон — surveys:exit-survey-completed.
     */
    'exit_survey_auto_trigger' => (bool) env('EXIT_SURVEY_AUTO_TRIGGER', false),

    /*
     | H4328 — полный пост расписания курса в чаты обучения (обзорное +
     | занятия 1–N жирным, ритм-строка авто). Гейтит ВСЕ каналы отправки:
     | свип courses:post-schedule --due, кнопку на курсе, авто-пост после
     | «Сгенерировать поток». MG 14-12-2026: полное расписание — дважды за курс
     | (веха старта и веха финиша), корректировка — следующие 4 занятия.
     | ВКЛЮЧАТЬ осознанно: SCHEDULE_FULL_POST_ENABLED=true + php artisan config:cache.
     */
    'schedule_full_post' => (bool) env('SCHEDULE_FULL_POST_ENABLED', false),

    // H4392 (MG 08-09-2026): еженедельный пост «Кто на чём закончил» в чат
    // «Институт» (care:weekly-finish). Получатель — TELEGRAM_INSTITUTE_CHAT_ID.
    'weekly_finish_report' => (bool) env('WEEKLY_FINISH_REPORT_ENABLED', false),

    /*
     | H4608 — MIC shadow classify-all-inbound: каждое входящее сообщение
     | поддержки (telegram + web) прогоняется через вендоренный MIC PHP-лоадер
     | (tools/message-intent-classifier) и пишется ТОЛЬКО в телеметрию
     | mic_shadow_classifications (per-plane {category, reason, null} +
     | near-miss top-2). OFF = ровно ноль вызовов MIC, поведение ответов
     | не меняется; текст сообщения нигде не пишется (только sha256-хеш).
     | Это НЕ рантайм-флип: staging→runtime остаётся за H3529 (precision
     | >=93% на корпусе). Включение телеметрии: MIC_SHADOW_CLASSIFY=true
     | + php artisan config:cache (human ops).
     */
    'mic_shadow_classify' => (bool) env('MIC_SHADOW_CLASSIFY', false),

    /*
     | H5022 (MG ruling Q14, digital-marketing grill 16-09-2026): автоматическое
     | повторное приглашение в кабинет через 48 ч после успешной оплаты, если
     | студент ни разу не входил (утечка «оплатил — не вошёл» 75,2 %).
     | Команда students:reinvite-48h (ежедневно по расписанию, --send).
     | ОДНО сообщение на пользователя (ActivityEvent reinvite_48h_sent —
     | маркер идемпотентности), Telegram при привязанном chat id, иначе email;
     | magic-ссылка входа без пароля. Kill switch: REINVITE_48H=false
     | + php artisan config:cache. По умолчанию ВКЛЮЧЕНО — решение MG 16-09-2026.
     */
    'reinvite_48h' => (bool) env('REINVITE_48H', true),

    /*
     | H5066 — публичная форма интереса на курс (/interest/{course}): три
     | интента (в следующий набор / купить запись / возобновить занятия),
     | записи в course_interest_requests, TG-уведомление кураторам и
     | Filament-витрина со счётчиком по курсам. Default OFF — маршруты 404.
     | Enable: COURSE_INTEREST_FORM=true + php artisan config:cache (на проде
     | включается ОТДЕЛЬНО, не этой поставкой). Никаких платежей внутри.
     */
    'course_interest_form' => (bool) env('COURSE_INTEREST_FORM', false),

    /*
     | Плашки занятий: фон из PSD курса + дата и номер занятия из расписания,
     | JPEG на ближайшие config('lesson_banners.lead_days') дней. Команда
     | lesson-banners:render (ежедневно) + API /api/lesson-banners/* для
     | n8n-воркфлоу «Плашки занятий», который кладёт файлы «ГГГГ-ММ-ДД.jpg» в
     | папки групп на Google Диске (их берёт обложкой ZOOM 1.4). Default OFF —
     | команда no-op, API 404. Enable: LESSON_BANNERS=true + config:cache.
     */
    'lesson_banners' => (bool) env('LESSON_BANNERS', false),

    /*
     | H5007 — payment logic fix wave 1 (audit AUDIT_PAYMENT_LOGIC_CORRECTNESS
     | 16-09-2026, HIGH rows H2/H3/H4/H7). ON: (H2) повторная PayPal-заявка того же
     | ученика по тому же тарифу с тем же txn/в тот же день отклоняется, а не
     | создаёт второй paid-платёж; (H3) PAYMENT.SALE.REFUNDED/REVERSED/DENIED
     | переводят платёж подписки в canceled (штатный откат доступа/праны) и
     | commitment в cancelled/failed; (H4) BILLING.SUBSCRIPTION.UPDATED берёт
     | статус из resource.status, отменённая/завершённая подписка не воскресает
     | (rejected_resurrection), устаревшее по update_time событие не применяется;
     | (H7) «Зачесть аванс» на ручной выплате гасит авансы FIFO не больше суммы
     | выплаты. OFF = прежнее поведение. H5 (unique-guard fulfilled_payment_id)
     | и H6 (окно payout-run) — чистые дефекты без флага. Включение:
     | PAYMENT_FIX_WAVE1=true + php artisan config:cache (human ops).
     | H5442 (решения D4/D11/D13/D14/D20, одна волна целиком): PayPal-заявка
     | сверяется с ценой тарифа в той же валюте, ±5% — автоподтверждение
     | (недоплата — уведомление ученику), вне допуска/без цены — pending;
     | стабильный ключ повтора claim_replay_key (unique); возврат удерживается
     | из выплаты один раз; один пакет выплаты на блок (settlement_key, unique);
     | RUB — источник истины, EUR выводится из итогового RUB после авансов,
     | отрицательный итог → 0 + типизированное исключение сверки; доступ
     | fail-closed (как GRANT_ACCESS_FAIL_CLOSED). Отчёт до/после:
     | php artisan money:p0-wave-report (только чтение).
     */
    'payment_fix_wave1' => (bool) env('PAYMENT_FIX_WAVE1', false),

    /*
     | H5443 (P1, E017): денежное ядро — неизменяемый журнал движений,
     | распределения и обязательства (таблицы money_*). Выключено = ни одной
     | записи вне теневого прогона (LedgerService::shadow, всегда откат);
     | ни один экран на ядро не переключён — чтение остаётся легаси до P4.
     | Отчёт бэкфилла (только чтение): php artisan money:ledger-backfill-report.
     */
    'money_ledger_core' => (bool) env('MONEY_LEDGER_CORE', false),

    /*
     | H5445 (P3, E017, D10): «полный возврат отзывает оставшийся доступ;
     | частичный возврат требует явного распределения по блокам». Включено =
     | строка возврата (refund_of_payment_id) частичной суммы без
     | start_block..end_block отвергается при сохранении; полный возврат снимает
     | access-only siblings и перестаёт давать доступ к урокам/группам,
     | частичный — только названные блоки. Выключено — прежнее поведение
     | (возврат доступа не трогает; сверка P3 показывает такие случаи как
     | исключения impossible_access / refund_without_blocks).
     */
    'money_refund_access_rules' => (bool) env('MONEY_REFUND_ACCESS_RULES', false),

    /*
     | H5445 (P3, E017, D1): ежедневная оперативная сверка по расписанию
     | (money:reconcile-daily --persist, 04:35). Выключено — плановый запуск
     | только пишет warning и пингует heartbeat «disabled»; ручной прогон
     | только чтения (money:reconcile-daily без --persist) работает всегда.
     | Сверка денег не создаёт и не меняет — пишет только свои таблицы
     | money_recon_* (прогон, исключения, след разрешения).
     */
    'money_daily_reconciliation' => (bool) env('MONEY_DAILY_RECONCILIATION', false),

    /*
     | H5444 (P2, E017, D11/D13/D14/D15/D16/D17): выплаты на версионированных
     | условиях и неизменяемых расчётных пакетах. Выключено = ни одной записи
     | в teacher_compensation_* / teacher_payout_package* (сервис отказывает,
     | PayoutWritesDisabled); ни один экран зарплат не переключён — чтение
     | остаётся легаси `teacher_payouts` до P4. Сверка нового и старого
     | (только чтение, работает при выключенном флаге):
     | php artisan money:payout-package-compare
     | Money-контур: дефолт OFF, включение в проде — отдельный ops-шаг
     | (MONEY_PAYOUT_PACKAGES=true + php artisan config:cache) ПОСЛЕ того, как
     | отчёт сверки сходится или оставляет только названные исключения.
     */
    'money_payout_packages' => (bool) env('MONEY_PAYOUT_PACKAGES', false),

    /*
     | H5480 (P3): зачисления банковской выписки как источник доказательств
     | bank_statement и дневной агрегатный контроль (QR-расчёты и агрегат
     | эквайринга против оплат окна). Выключено — импорт выписки по-прежнему
     | работает и складывает строки, но сверка их НЕ читает: источник остаётся
     | missing, прогон incomplete, ни одного исключения не открывается.
     | Money-контур: дефолт OFF, включение в проде — отдельный ops-шаг
     | (MONEY_BANK_STATEMENT_CREDITS=true + php artisan config:cache) ПОСЛЕ
     | первого импорта реальной выписки и зелёного прогона без --persist.
     | Денег не создаёт и не меняет — только свои таблицы bank_statement_*.
     */
    'money_bank_statement_credits' => (bool) env('MONEY_BANK_STATEMENT_CREDITS', false),

    /*
     | Booked outgoing Tochka transfers as immutable payroll evidence.
     | Evidence import never creates payments or teacher_payouts. OFF until
     | identities and historical allocations have been reviewed by accounting.
     */
    'money_tochka_teacher_transfers' => (bool) env('MONEY_TOCHKA_TEACHER_TRANSFERS', false),

    /*
     | Role-gated, read-only October payroll readiness census and private
     | export. It never creates payments or teacher_payouts. Missing or stale
     | evidence holds positive lines. Default OFF until acceptance evidence is
     | green and the accountant is ready to use the surface.
     */
    'teacher_payroll_readiness' => (bool) env('TEACHER_PAYROLL_READINESS', false),

    /*
     | Approved direct-receipt policy: count cash received by a teacher as
     | course revenue, calculate the normal teacher percentage, then offset
     | the cash already held. Default OFF for shadow comparison before the
     | October transfer run.
     */
    'teacher_direct_receipt_revenue_parity' => (bool) env('TEACHER_DIRECT_RECEIPT_REVENUE_PARITY', false),

    /*
     | Студент сам оставляет отзыв в кабинете (/dvaram/otzyv). Отзыв ждёт
     | модерации (Маркетинг → Отзывы, «Одобрить») и только после неё попадает
     | в общий пул — на страницу входа и в /otzyvy; админам уходит сообщение
     | в Telegram. Выключено — страница отвечает 404, кнопки в кабинете и
     | на /otzyvy не показываются; модерация уже присланных работает всегда.
     */
    'student_testimonials' => (bool) env('STUDENT_TESTIMONIALS', false),

    /*
     | Money-контур: «Разбить оплату блока на другую группу» (Студенты →
     | массовое действие). Студент оплатил блок N целиком в курсе-когорте A, но
     | со 2-й половины учится в курсе-когорте B: платёж A становится
     | block_N_h1 на свою долю, на курсе B заводится block_N_h2 на остаток — так
     | открываются уроки обеих половин и выручка делится между группами. Сухой
     | прогон доступен всегда, применение — только при включённом флаге.
     | Дефолт OFF; боевое включение — отдельный шаг после проверки разметки
     | половин (lessons.block_half) в обоих курсах.
     */
    'payment_block_half_split' => (bool) env('PAYMENT_BLOCK_HALF_SPLIT', false),

    /*
     | Money-контур: строгое покрытие блоков при расчёте долга (кабинет,
     | «Должники», напоминания). Бронь и пробное без границ блоков сейчас
     | читаются как «оплачен весь курс» и прячут долг навсегда; возврат
     | («Расход») делает то же в кабинете. Включено — бронь/пробное остаются
     | оплатой курса, но блок не покрывают; возврат и выплата ЗП не считаются
     | покупкой вовсе. Дефолт OFF: включение добавит долги ученикам, которые
     | начинали с брони (перепись на проде 28-09-2026: 3 пары, все гр.60).
     */
    'debt_strict_block_coverage' => (bool) env('DEBT_STRICT_BLOCK_COVERAGE', false),

    /*
     | Money-контур, ЗП преподавателей: из базы начисления вычитаются только
     | НАСТОЯЩИЕ возвраты студентам — «Расход», привязанный к исходной оплате,
     | несущий блоки или записанный на покупателя курса. Выплаты самим
     | преподавателям, реклама, налоги и зарплаты кураторов, внесённые тем же
     | тарифом «Расход», базу больше не режут (прод 29-09-2026: курс 348 — выплаты
     | самому преподавателю ÷12 уменьшали базу блока в разы). Дефолт OFF;
     | перед включением — php artisan salary:refund-filter-report и решение
     | финансового руководителя.
     */
    'salary_returns_student_refunds_only' => (bool) env('SALARY_RETURNS_STUDENT_REFUNDS_ONLY', false),

    /*
     | 152-ФЗ: сервер отклоняет публичную форму без галочки согласия на
     | обработку ПДн (pd_consent). Галочка обязательна в браузере и пишется в
     | журнал consents при любом значении флага. Дефолт OFF: включать после
     | повторного скана sitemap — пропущенная форма иначе молча теряет заявки.
     | Страница оплаты сюда не входит — у неё свой флаг ниже (money-контур).
     */
    'pd_consent_enforce' => (bool) env('PD_CONSENT_ENFORCE', false),

    /*
     | 152-ФЗ, money-контур: обязательность согласия на ПДн на ДЕНЕЖНЫХ формах
     | (заявка об оплате банком/PayPal/от юрлица, оплата от преподавателя,
     | пополнение баланса, пробное) и браузерный required у их галочки.
     | Саму страницу оплаты (/payment/create) этот ключ больше НЕ гейтит: с
     | 24-11-2026 (рулинг MG) согласие там обязательно ВСЕГДА и для гостя, и для
     | залогиненного студента — см. ConsentRules::pdForCheckout().
     */
    'checkout_pd_consent_enforce' => (bool) env('CHECKOUT_PD_CONSENT_ENFORCE', false),

    /*
     | 152-ФЗ ст. 5 ч. 7: ежедневная команда privacy:prune --scheduled обнуляет
     | IP-адреса старше config('privacy.ip_retention_days') (дефолт 180) в
     | журналах активности. Дефолт OFF — включать после утверждения срока
     | хранения и вписывания его в политику. Сухой прогон работает всегда:
     | php artisan privacy:prune [--report]
     */
    'privacy_prune' => (bool) env('PRIVACY_PRUNE', false),

    /*
     | Hermes W1 роль 23 `schedule-keeper` (H6187, пакет hermes-24-01a10bca):
     | детерминированный ответ о расписании из канонической таблицы schedules —
     | время наблюдения, переносы/отмены за 14 дней, двойное время для не-МСК
     | студентов, а пустое/подозрительно дальнее расписание помечается
     | requires_human_verification вместо уверенного ответа. Только чтение,
     | без LLM и без записи в расписание. ВЫКЛ по умолчанию (роль OFF —
     | запуск волны W1 остаётся за гейтами E026): включение
     | HERMES_SCHEDULE_KEEPER=true + config:cache — deploy-шаг человека.
     */
    'hermes_schedule_keeper' => (bool) env('HERMES_SCHEDULE_KEEPER', false),

    /*
     | Hermes human-send в TG и web (H6183, пакет hermes-24-01a10bca):
     | отправка черновика одним нажатием аутентифицированного куратора через
     | SupportHumanSendService — актёр обязан быть человеком (агентский вызов
     | отказ без единой записи), идемпотент по повтору approval и повтору
     | webhook (статус pending + клейм (конвертация, текст)), доставка пишет
     | только в стор (pending TelegramSupportMessage / ChatMessage +
     | broadcast) без сетевых вызовов. Под флагом очередь черновиков
     | дополнительно принимает web-черновики (chat_message). ВЫКЛ по
     | умолчанию: включение HERMES_HUMAN_SEND=true + config:cache —
     | deploy-шаг человека.
     */
    'hermes_human_send' => (bool) env('HERMES_HUMAN_SEND', false),

    /*
     | Hermes W1 роль 20 `faq-rag` (H6185, пакет hermes-24-01a10bca):
     | RAG-сборка ответа с ПРОВЕРЯЕМЫМИ цитатами — вход маскируется ДО LLM
     | (H6182), контур-гейт на общем классификаторе H6190, ретривал H2448 +
     | score floor H3766 B5, ответ только с маркером [cite:chunk_id],
     | разрешимым против утверждённого FAQ-корпуса (missing/stale/
     | contradictory цитата = отказ или человеку). Mock-LLM путь, никаких
     | платных API и исходящих отправок (human-send per H6183). ВЫКЛ по
     | умолчанию (роль OFF — W1 deploy gate stays OFF): включение
     | HERMES_FAQ_RAG=true + config:cache — deploy-шаг человека.
     */
    'hermes_faq_rag' => (bool) env('HERMES_FAQ_RAG', false),

    /*
     | Hermes W1 роль 85 `access-provisioner` (H6189, пакет hermes-24-01a10bca):
     | READ-ONLY диагностика доступа + проект исправления как ДАННЫЕ для
     | человека — действующее/истёкшее/чужое/отсутствующее право, объяснение
     | основания (оплата), проект операции (grant/extend/revoke/rebind/none).
     | НИКАКИХ реальных изменений доступов (access mutations запрещены
     | абсолютно): проект исполняется только подтверждением человека. Вход
     | маскируется ДО обработки (H6182, fail-closed), маршрутизация — общий
     | слой H6190, квота H6174 (default OFF) ограничивает композицию
     | черновика. Никаких платных API и исходящих отправок (human-send per
     | H6183). ВЫКЛ по умолчанию (роль OFF — W1 deploy gate stays OFF):
     | включение HERMES_ACCESS_DIAGNOSTICS=true + config:cache — deploy-шаг
     | человека.
     */
    'hermes_access_diagnostics' => (bool) env('HERMES_ACCESS_DIAGNOSTICS', false),

    /*
     | Hermes W1 роль 65 `payment-reconciler` (H6188, пакет hermes-24-01a10bca):
     | READ-ONLY предложение сверки оплат — синтетические payment/duplicate/
     | refund/mismatch данные сверяются с записями Systema и ожиданиями
     | (курс/баланс), находки адресуются человеку через human-send (H6183).
     | ZERO money-мутаций, ZERO платёжных API и LLM-вызовов (предложение
     | композится детерминированно), PII fail-closed (H6182), маршрутизация —
     | общий слой H6190, квота H6174 (default OFF — log-only). ВЫКЛ по
     | умолчанию (роль OFF — W1 deploy gate stays OFF): включение
     | HERMES_PAYMENT_RECONCILER=true + config:cache — deploy-шаг человека.
     */
    'hermes_payment_reconciler' => (bool) env('HERMES_PAYMENT_RECONCILER', false),

    /*
     | Быстрая запись на бесплатный мини-курс «Подготовительная группа» для
     | рекламного трафика из VK-бота: /k/{mini_courses.slug}/start — имя + email
     | + согласие ПДн → кабинет, платёж 0 ₽ по штатному пути Payment (доступ,
     | course_user = старт дрипа), автовход и сразу в курс. Существующий email
     | не логинится — ему уходит одноразовая ссылка. Под флагом попап рассылки
     | на лендинге мини-курса скрыт, а кнопка бесплатного тарифа ведёт на /start.
     | ВЫКЛ по умолчанию (money-контур): MINI_COURSE_QUICK_ENROLL=true +
     | config:cache — deploy-шаг человека.
     */
    'mini_course_quick_enroll' => (bool) env('MINI_COURSE_QUICK_ENROLL', false),

    /*
     | Запись в группу из лички (20-10-2026). Студент пишет «запишите меня на
     | субботу 11» / «готова оплатить» — EnrollmentGroupResolver по номеру
     | группы или дню+часу находит ОДНУ группу, автоответ отдаёт чекаут блока
     | этой группы с подписанным ?group=. Неоднозначно → подсказка куратору со
     | списком кандидатов. Сумма — только из Tariff (kind 'facts').
     | ВЫКЛ по умолчанию (денежный контур): SUPPORT_ENROLL_PAY_LINK=true.
     */
    'support_enroll_pay_link' => (bool) env('SUPPORT_ENROLL_PAY_LINK', false),

    /*
     | 22-10-2026: «как оплатить? / не могу оплатить через кабинет» в личке →
     | бот спрашивает, что именно и какой блок (варианты с ценой из Tariff),
     | по ответу — ссылка на чекаут; неразборчивый ответ — подсказка куратору.
     | Пилотный список enroll_pilot_telegram_ids действует и здесь.
     | ВЫКЛ по умолчанию (денежный контур): SUPPORT_PAY_CLARIFY=true.
     */
    'support_pay_clarify' => (bool) env('SUPPORT_PAY_CLARIFY', false),

    /*
     | 22-10-2026: разговор об оплате/записи понимает локальная LLM (Ollama),
     | читая весь диалог (студент, бот, куратор). off — нет; shadow — модель
     | решает, решение пишется событием dm_pay_llm_shadow, отвечают регулярки;
     | live — отвечает решение модели (суммы и ссылки — всё равно из Tariff).
     */
    'support_pay_dialog_llm' => in_array(env('SUPPORT_PAY_DIALOG_LLM', 'off'), ['shadow', 'live'], true)
        ? (string) env('SUPPORT_PAY_DIALOG_LLM')
        : 'off',

    /*
     | Выбранная группа в платеже: чекаут пишет payments.group_id из
     | подписанной ссылки, grantAccess() на курсе с НЕСКОЛЬКИМИ группами
     | выдаёт только её. Курс с одной группой — поведение прежнее.
     | ВЫКЛ по умолчанию (money-контур): GRANT_CHOSEN_GROUP=true.
     */
    'grant_chosen_group' => (bool) env('GRANT_CHOSEN_GROUP', false),

    /*
     | После оплаты студенту уходит ссылка-заявка в Telegram-чат его группы
     | (creates_join_request, бот @zapisi_ORSbot). Заявку бот одобряет сам,
     | только если у Telegram-аккаунта есть оплаченное активное членство в
     | этой группе и нет снятия за долг; иначе заявка висит, кураторам алерт.
     | Требует: бот — админ с can_invite_users, вебхук с chat_join_request
     | (php artisan zapisi:set-webhook). ВЫКЛ по умолчанию: PAID_CHAT_JOIN_REQUEST=true.
     */
    'paid_chat_join_request' => (bool) env('PAID_CHAT_JOIN_REQUEST', false),

    /*
     | Пилот записи через личку (21-10-2026): Telegram ID через запятую.
     | Непусто — ссылка на оплату группы, ссылка-заявка после оплаты и
     | автоодобрение работают ТОЛЬКО для этих аккаунтов, остальным — как при
     | выключенных флагах (без ответов и алертов). Пусто — для всех.
     | Пример: ENROLL_PILOT_TELEGRAM_IDS=123456789
     */
    'enroll_pilot_telegram_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENROLL_PILOT_TELEGRAM_IDS', ''))))),

    /*
     | H6395 lever 2 (GTD WIC) — доверие заявки через ClaimTrustPolicy.
     | ВЫКЛ (default): легаси User::isEstablishedClaimStudent() — возраст
     |   ≥ CLAIM_TRUST_MIN_AGE_DAYS (7) сут ИЛИ проведённый платёж.
     | ВКЛ: ClaimTrustPolicy::isPreexistingVerified() с порогом ИЗ КОНФИГА КАНАЛА
     |   (services.{paypal,bank_claim,gasuns_pay}.trust_min_account_age_hours).
     |   Дефолт 168 ч = 7 сут, поэтому включение без env-тюнинга семантику НЕ
     |   меняет; понижение порога — сознательное решение по денежному контуру.
     | Включение в проде — отдельный ops-шаг (env + config:cache), не мерж PR.
     */
    'claim_trust_policy' => (bool) env('CLAIM_TRUST_POLICY_ENABLED', false),

    /*
     | H7803 — рантайм-флип топик-классификатора на синхронизированные правила
     | пакета (support:rules-sync, pattern_hash NOT NULL). ВЫКЛЮЧЕН по умолчанию:
     | OFF = ровно прежнее поведение (легаси mb_stripos, synced-строки невидимы).
     | ON: SupportTopicClassifier матчит PCRE-паттерны в семантике reference-
     | движка (нормализация, priority asc, negations, первый матч), синхронизи-
     | рованный набор идёт первым, легаси-ключевые слова — фолбэк (на проде
     | легаси-строк нет, поэтому ON = YAML-истина). Классификатор аналитика-
     | только: автоответы/платежи/доступы не затрагиваются (H3529 фенс).
     | Гейт включения — precision ≥0.93 на категорию при n≥30 на masked-корпусе
     | (VERIFICATION_SELF_SERVE_CLASSIFIER_2026H2.md); процедура флипа —
     | docs/IMPLEMENTATION_SELF_SERVE_WAVE1_2026H2.md §H7803.
     | Включение: SUPPORT_TOPIC_SYNCED_RULES=true + php artisan config:cache.
     */
    'support_topic_synced_rules' => (bool) env('SUPPORT_TOPIC_SYNCED_RULES', false),

    /*
     | H7968 — атрибуция «клик по офферу кабинета → подтверждённая оплата».
     | ВЫКЛ (default): ровно прежнее поведение, offer.purchase не пишется.
     | ВКЛ: PaymentTelemetryObserver дописывает offer.purchase (ровно одна
     |   запись на платёж, дедупликация по payment_id) при переходе статуса в
     |   Payment::PAID_STATUSES, если у того же пользователя есть свежий
     |   offer.click (окно — cabinet_offer_attribution_window_days ниже).
     | Это ТОЛЬКО телеметрия: обработка платежей, выдача доступа, суммы и
     |   тарифы не трогаются; связка наблюдательная, не причинная.
     | Включение в проде — отдельный ops-шаг (env + config:cache), не мерж PR.
     */
    'cabinet_offer_attribution' => (bool) env('CABINET_OFFER_ATTRIBUTION', false),

    /*
     | H7968 — окно связки «клик → подтверждение оплаты», суток. Клик старше
     | окна на момент подтверждения — просроченный, в атрибуцию не идёт.
     */
    'cabinet_offer_attribution_window_days' => (int) env('CABINET_OFFER_ATTRIBUTION_WINDOW_DAYS', 7),

    /*
     | Гостевые места на живые занятия чужих курсов (01-12-2026).
     | Студент может ОДИН раз бесплатно попасть на живое занятие курса, на
     | котором не учится: в кабинете видит блок «Бесплатное знакомство» с
     | курсами, где админ включил флаг «разовое бесплатное посещение», и сам
     | занимает место (квота — см. config/cross_course_access.php).
     |
     | ВЫКЛ (default): кабинета и самозаписи нет, роуты отдают 404 — ровно
     | прежнее поведение. Места, выданные менеджером в админке, и уже занятые
     | места продолжают работать: гейт входа в трансляцию от флага не зависит
     | (иначе отключение фичи выкинуло бы людей с оплаченного занятия).
     | Включение: CROSS_COURSE_GUEST_SEATS=true в .env + config:cache.
     */
    'cross_course_guest_seats' => (bool) env('CROSS_COURSE_GUEST_SEATS', false),

    /*
     | H8796 — квартальные (−5%) и годовые (−15%) тарифы на длинных курсах
     | (Кочергина, Бюлер, оба курса Лейтана, Бхагавадгита от Ивана) с гейтом
     | права на скидку по активной подписке (≥2 000 ₽/мес «Шикша» → −5%,
     | ≥5 000 ₽/мес «Арий» → −15%) и переключателем срока на /k/... и /checkout.
     | ВЫКЛ по умолчанию: прод-инертно до LONG_COURSE_TERM_TARIFFS_ENABLED=true.
     */
    'long_course_term_tariffs' => (bool) env('LONG_COURSE_TERM_TARIFFS_ENABLED', false),

    /*
     | H8796 — расчёт EUR-цен с обычным округлением вверх (`ceil`).
     | ТОЛЬКО для внутренних расчётов/справок: в боевых ценах учеников на
     | PayPal всегда используется `roundUpToNice` (коридор +3–6% к кратному 5,
     | т.к. вывод PayPal в рубли стоит минимум 10%). Не включать на проде.
     */
    'paypal_eur_ceil' => (bool) env('PAYPAL_EUR_CEIL_ENABLED', false),

    /*
     | PQC-инвентарь §2/§5, lane B: запись персистентных финансовых хэшей
     | (`ip_expenses.import_hash`, `rerecord:`-ключей ledger) в формате
     | `sha256:<hex>`. Dual-read старого и нового вида включён всегда — он
     | только не даёт дублировать уже импортированную строку/сторно.
     |
     | ВЫКЛ по умолчанию: merge не меняет формат новых записей, прод-инертно.
     | Включение — отдельный human-шаг: PQC_FINANCIAL_SHA256_ENABLED=true
     | в .env + php artisan config:cache, после проверки dry-run backfill'а.
     */
    'pqc_financial_sha256' => (bool) env('PQC_FINANCIAL_SHA256_ENABLED', false),

    /*
     | Z8N - каркасный гейт сдачи ДЗ (пилот op.sandhi_split). ВЫКЛ по умолчанию:
     | урок не несёт рунг/id операции, поэтому гейт узнаёт сандхи-задание только
     | по тексту задания и не должен включаться без решения человека.
     | Когда включён: при сдаче сандхи-ДЗ студент обязан показать деление,
     | правило и проверку; сервер отказывает без них, а показанное добавляется
     | в сообщение сдачи структурированным блоком. Черновики не гейтуются.
     | Включение: HOMEWORK_FRAME_GATE=true в .env + config:cache.
     */
    'homework_frame_gate' => (bool) env('HOMEWORK_FRAME_GATE', false),

    /*
     | 14-12-2026: оплата блоков 13+ курса Бюлера требует «Шикши» или «Ария»,
     | оплаченной до 19.12.2026. Правило действует на всех учеников курса.
     | 23-12-2026: промо-триал не считается; персональное исключение —
     | users.buhler_block_club_gate_waiver (тумблер только у суперадмина).
     | Аварийный OFF — BUHLER_BLOCK_CLUB_GATE=false.
     */
    'buhler_block_club_gate' => (bool) env('BUHLER_BLOCK_CLUB_GATE', true),

    // Предупреждения о переводе часов. Включать отдельно после согласования расписания.
    'dst_shift_alerts' => env('DST_SHIFT_ALERTS_ENABLED', false) === true,

    // Только видео прошедшего занятия по самозаписи. Не зависит от набора новых гостей.
    'cross_course_guest_recordings' => (bool) env('CROSS_COURSE_GUEST_RECORDINGS', false),
];
