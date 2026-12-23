<?php

declare(strict_types=1);

/**
 * Членство (H2644): бесплатный уровень «Свободный» + «Клуб».
 *
 * Продуктовая спецификация — SPEC_SAMSKRTE_MEMBERSHIP_LADDER_FOUR_LEVELS_2026 §6
 * (Uprava, приватный хаб). Здесь только то, что нужно коду.
 *
 * Механика оплаты на 01-09-2026 — РУЧНОЕ продление через обычный чекаут:
 * авто-списания нет (TOCHKA_RECURRING_ENABLED не задан, billing_subscriptions
 * пуст). Поэтому оплаченный период ЗАКАНЧИВАЕТСЯ, и его снимает демон
 * `membership:expire-club`, а не банк.
 */
return [

    'tiers' => [
        'free' => ['monthly_price' => 0],
        'basic' => ['monthly_price' => 1000],
        'club' => ['monthly_price' => 2000],
        // H3916 (ратифицировано MG 06-09-2026, сетка A): годовая подписка на
        // архив «в записи». Точные цены за срок — в term_prices; quarterly
        // 5 500 — пробный квартал тира Standard.
        'standard' => [
            'monthly_price' => 1667,
            'term_prices' => [3 => 5500, 12 => 20000],
        ],
        'professional' => [
            'monthly_price' => 2917,
            'term_prices' => [12 => 35000],
        ],
        // Top is deliberately unpriced for checkout until its separate go/no-go.
        'top' => ['monthly_price' => 5000],
    ],

    /*
     * Лестница подписей с 01-12-2026 (рулинг 27-11): только подписи и гейты,
     * внутренние ключи free/basic/club/top остаются прежними. override=null
     * означает «решить по дате»; true/false — принудительный режим для отката.
     */
    'ladder_v2' => [
        'start_date' => env('MEMBERSHIP_LADDER_V2_DATE', '2026-12-01'),
        'override' => env('MEMBERSHIP_LADDER_V2_ENABLED', null),
        'labels' => [
            'free' => 'Базовый',
            'basic' => 'Оптимальный',
            'club' => 'Максимальный',
            'top' => 'Премиум',
        ],
        'legacy_labels' => [
            'free' => 'Свободный',
            'basic' => 'Базовый',
            'club' => 'Клуб',
            'top' => 'Максимальный',
        ],
    ],

    'terms' => [
        1 => ['discount_percent' => 0],
        3 => ['discount_percent' => 5],
        12 => ['discount_percent' => 15],
    ],

    /*
     | H8790 — утверждённое предложение 03-12-2026 (валидировано MG). Действует
     | ТОЛЬКО при features.membership_three_tier_offer = ON. Сроки считаются по
     | полному месячному тарифу, без сезонных скидок membership.terms:
     | Шикша 2 000 / 6 000 / 24 000 ₽, Арий 5 000 / 15 000 / 60 000 ₽ за 1/3/12 мес.
     | Исторические ключи (free/basic/club/top) и архивные продукты не меняются;
     | при OFF расчёт цены прежний. Цены не берутся из запроса клиента — только
     | из строки тарифа и этой сетки (ThreeTierOffer::guardCheckout).
     */
    'offer_2026_12' => [
        'launch_date' => '2026-12-01',
        'labels' => [
            'free' => 'Чандала',
            'club' => 'Шикша',
            'top' => 'Арий',
        ],
        'tiers' => [
            'club' => ['title' => 'Шикша', 'term_prices' => [1 => 2000, 3 => 6000, 12 => 24000]],
            'top' => ['title' => 'Арий', 'term_prices' => [1 => 5000, 3 => 15000, 12 => 60000]],
        ],
        'free' => [
            'intro_lessons' => 64,
            'monthly_lessons' => 1,
        ],
    ],

    'capabilities' => [
        'enhanced_cabinet' => 'basic',
        'library' => 'basic',
        'standard_exercises' => 'basic',
        'benefits' => 'basic',
        'recordings' => 'club',
        'personalised_exercises' => 'club',
        'maximum_tooling' => 'club',
        'grammar_concordance' => 'club',
        // H8849: lesson-first разборы Бюлера (поурочный конкорданс + гиды-маршруты)
        // — клубный сервис; в цену клуба входит без отдельного чекаута (D8).
        'lesson_first_concordance' => 'club',
        'metodichki' => 'club',
        // Открытые уроки (гостевые места на чужие живые занятия): минимальный
        // тир — Standard/2000; месячная квота — в membership.open_lessons.
        'open_lessons' => 'club',
        'private_archives' => 'top',
        'additive_samudra' => 'top',
        // H4832: преподавательский глоссарий — агрегат живой преподавательской
        // речи (кириллическая форма → SLP1 лемма, freq ≥ 20, 42-курсовой
        // профиль). Поверхность тира Top; включается флагом
        // features.teaching_glossary в дополнение к этому минимуму.
        'teaching_glossary' => 'top',
    ],

    'recording_gate' => [
        'pilot_user_ids' => env('MEMBERSHIP_RECORDING_PILOT_USERS', ''),
        'pilot_started_at' => env('MEMBERSHIP_RECORDING_PILOT_STARTED_AT', ''),
        'pilot_size' => 20,
        'pilot_hours' => 48,
    ],

    'public_feed' => [
        'version' => env('MEMBERSHIP_PUBLIC_FEED_VERSION', '2026-08-17.1'),
        'window_start' => env('MEMBERSHIP_PUBLIC_FEED_WINDOW_START', '2026-09-01'),
        'window_end' => env('MEMBERSHIP_PUBLIC_FEED_WINDOW_END', '2026-10-31'),
        'membership_launch_date' => env('MEMBERSHIP_LAUNCH_DATE', '2026-09-01'),
        'samskrte_host' => env('MEMBERSHIP_SAMSKRTE_HOST', 'samskrte.ru'),
        'samskrtam_host' => env('MEMBERSHIP_SAMSKRTAM_HOST', 'samskrtam.ru'),
    ],

    /*
     | H2745 private archive offers. The public feed reads none of these rows.
     | Eligibility is derived from paid Payments on the listed historical
     | courses; no emails, contact lists or purchaser identities enter config.
     */
    'private_archives' => [
        'archives' => [
            'yoga_sutras' => [
                'title' => 'Архив «Йога-сутры Патанджали»',
                'description' => 'Закрытое предложение для подтверждённых участников прежних потоков.',
                'enabled' => (bool) env('PRIVATE_ARCHIVE_YOGA_SUTRAS', false),
                'offer_course_slug' => env('PRIVATE_ARCHIVE_YOGA_OFFER_SLUG', 'ioga-sutry-patandzali-1-potok-2025'),
                'eligibility_course_slugs' => array_values(array_filter(array_map('trim', explode(',', (string) env(
                    'PRIVATE_ARCHIVE_YOGA_ELIGIBILITY_SLUGS',
                    'ioga-sutry-patandzali-1-potok-2025,ioga-sutry-patandzali-2-potok-2025-2026'
                ))))),
            ],
            'soboleva_ayurveda' => [
                'title' => 'Архив аюрведы Е. Соболевой',
                'description' => 'Закрытое предложение для подтверждённых покупателей курса.',
                'enabled' => (bool) env('PRIVATE_ARCHIVE_SOBOLEVA_AYURVEDA', false),
                'offer_course_slug' => env('PRIVATE_ARCHIVE_SOBOLEVA_OFFER_SLUG', 'aiurveda-soboleva-v-zapisi'),
                'eligibility_course_slugs' => array_values(array_filter(array_map('trim', explode(',', (string) env(
                    'PRIVATE_ARCHIVE_SOBOLEVA_ELIGIBILITY_SLUGS',
                    'osnovy-aiurvedy-ocno'
                ))))),
            ],
            'druzhinin_ayurveda' => [
                'title' => 'Архив аюрведы А. Дружинина',
                'description' => 'Закрытое предложение для подтверждённых покупателей курса.',
                'enabled' => (bool) env('PRIVATE_ARCHIVE_DRUZHININ_AYURVEDA', false),
                'offer_course_slug' => env('PRIVATE_ARCHIVE_DRUZHININ_OFFER_SLUG', 'povtornaia-aiurveda-v-zapisi'),
                'eligibility_course_slugs' => array_values(array_filter(array_map('trim', explode(',', (string) env(
                    'PRIVATE_ARCHIVE_DRUZHININ_ELIGIBILITY_SLUGS',
                    'povtornaia-aiurveda'
                ))))),
            ],
        ],
    ],

    'club' => [
        /*
         | Slug курса-членства. Курс и три тарифа (месяц/квартал/год) заводит
         | человек в Filament — это ops-шаг, а не работа агента (§7 п.5).
         | Пока курса с таким slug нет, весь клубный контур — no-op.
         */
        'course_slug' => env('CLUB_COURSE_SLUG', 'club'),

        /*
         | Грейс после конца оплаченного периода, дни. Дефолт 3 —
         | ARCHITECTURE_TOCHKA_RECURRING_BILLING_MODES_2026 §11 D2.
         | Смысл: продлившийся в последний день НЕ теряет доступ на час
         | из-за того, что демон отработал раньше вебхука оплаты.
         */
        'grace_days' => (int) env('CLUB_GRACE_DAYS', 3),

        /*
         | Срок по умолчанию (месяцев), если платёж лежит на клубном курсе,
         | но его ключ доступа не в форме `club_{N}m` (ручной платёж из
         | админки, импорт). Меньше срока продать нельзя — берём месяц.
         */
        'default_term_months' => (int) env('CLUB_DEFAULT_TERM_MONTHS', 1),

        /*
         | Верхняя граница срока одного платежа, месяцев. Защита от опечатки
         | в Filament («120» вместо «12») — платёж на 10 лет клуба.
         */
        'max_term_months' => (int) env('CLUB_MAX_TERM_MONTHS', 12),
    ],

    'open_lessons' => [
        /*
         | Сколько гостевых занятий («Открытые уроки») даёт подписка в месяц.
         | Квота на аккаунт, месячная; считается по самозаписям текущего месяца.
         | Стандарт/2000 — 3, Топ/5000 — 6. Один курс — одно место
         | (cross_course_access.per_course_limit) продолжает действовать.
         */
        'monthly_quota' => [
            'club' => 3,
            'standard' => 3,
            'top' => 6,
            'professional' => 6,
        ],
    ],

    /*
    | Карточка «Подписка» в кабинете (08-12-2026): что входит в оплаченный
    | уровень — короткий список строками витрины /klub. Витрины две, и обещают
    | они разное, а карточка не может обещать больше той, что перед студентом:
    |
    |  includes        — месячная лестница, таблица «Что входит»
    |                   (resources/views/shop/club.blade.php);
    |  offer_includes  — предложение H8790 «Чандала/Шикша/Арий», списки
    |                   карточек (resources/views/shop/club-three-tier.blade.php).
    |
    | Какую брать — решает MembershipLabels::includesFor() по флагу предложения.
    | Обе витрины пишут списки прямо в Blade, поэтому здесь копия: меняете
    | витрину — меняйте и её (дословно; сверяет
    | MembershipStatusSurfacesTest). «Игры и открытые уроки» не перечисляем —
    | они у всех уровней; «…по каким курсам» лестницы склеиваем в одну строку
    | с ИИ-ответами. Уровни вне предложения (basic, архивные) offer_includes не
    | описывает — для них берётся includes.
    */
    'cabinet' => [
        'includes' => [
            'basic' => ['Напоминания, когда платить', 'Библиотека и стандартные упражнения'],
            'club' => ['Напоминания, когда платить', 'Библиотека и стандартные упражнения', 'ИИ-ответы на основе оцифрованных грамматик — по пройденным курсам'],
            'top' => ['Напоминания, когда платить', 'Библиотека и стандартные упражнения', 'ИИ-ответы на основе оцифрованных грамматик — по любым курсам', 'Запросы по стенограммам, презентациям и видео'],
            'standard' => ['Архив записей'],
            'professional' => ['Архив записей', 'Живые вебинары года', 'Бонусный курс'],
        ],
        'offer_includes' => [
            'club' => [
                'Все тренажёры и интерактивные упражнения',
                'Поиск по «Конкордансу грамматик» и методички',
                'Напоминания, когда и сколько платить',
                'Открытые уроки других курсов — 3 места в месяц',
                'Ответы ИИ Сократа по пройденным курсам',
            ],
            'top' => [
                'Всё, что входит в «Шикшу»',
                'Архив записей и библиотека курсов',
                'Веб-поиск «Пахтание океана» по параллельным корпусам',
                'Открытые уроки других курсов — 6 мест в месяц',
                'Запросы к ИИ Сократу по стенограммам и видео',
            ],
        ],

        /*
         | H8803 — строки, которые обещают ФУНКЦИЮ, а не право тарифа.
         |
         | Пока флаг функции выключен, строки нет ни в карточке кабинета
         | (MembershipLabels::includesFor), ни на витрине (оба шаблона /klub):
         | обещать «Ответы ИИ Сократа» при выключенном features.lesson_ai —
         | значит продавать то, чего на проде нет. Включили флаг — строки
         | вернулись сами, без правки текста.
         */
        'feature_lines' => [
            'ИИ-ответы на основе оцифрованных грамматик — по пройденным курсам' => 'lesson_ai',
            'ИИ-ответы на основе оцифрованных грамматик — по любым курсам' => 'lesson_ai',
            'Запросы по стенограммам, презентациям и видео' => 'lesson_ai',
            'Ответы ИИ Сократа по пройденным курсам' => 'lesson_ai',
            'Запросы к ИИ Сократу по стенограммам и видео' => 'lesson_ai',
            '3 пробных запроса к ИИ Сократу' => 'lesson_ai',
        ],
    ],

    'free_tier' => [
        /*
         | Срок разового гранта бесплатного уровня, дни (§6: «30-day grant»).
         */
        'grant_days' => (int) env('FREE_TIER_GRANT_DAYS', 30),

        /*
         | Метка в lesson_access_grants.reason. Кампания (H2566) передаёт свою
         | через --reason, чтобы конверсию можно было посчитать отдельно; на
         | «не копить» проверяются ВСЕ гранты бесплатного уровня, независимо
         | от метки (см. FreeTierLessonGranter::REASON_PREFIX).
         */
        'reason' => env('FREE_TIER_GRANT_REASON', 'free_tier_monthly'),

        /*
         | H2899 — можно ли ДЕМОНУ писать гранты, или бесплатный уровень
         | доставляется только кампанией (явный --user / --users-file).
         |
         | Почему по умолчанию ВЫКЛЮЧЕНО. `MEMBERSHIP_FREE_TIER` во всех
         | документах описан как «месячные гранты 350 уснувшим (D6 вариант «а»,
         | кампания H2566)», и эти 350 — плательщики, молчащие **>12 месяцев**
         | (D6 §4.1; H2566 воспроизвёл 351/247). Но правило отбора демона,
         | `FreeTierLessonGranter::eligibleUserIds()`, фильтра по давности не
         | имеет вовсе: оно сортирует по «давно не платил» и берёт верхние N.
         | Замер на проде 16-08-2026: демон видит **923** кандидата против 372
         | в двенадцатимесячной когорте — то есть включение флага раздавало бы
         | доступ в 2,5 раза более широкой аудитории, чем написано в документах,
         | по 200 в сутки, молча.
         |
         | Расхождение НЕ чинится подгонкой правила демона: «кому подарить» —
         | решение человека, а не следствие сортировки. Поэтому демон по
         | умолчанию только отчитывается, а выдаёт кампания с явным списком.
         | Включить авто-выдачу обратно: FREE_TIER_DAEMON_APPLY=true.
         */
        'daemon_apply' => (bool) env('FREE_TIER_DAEMON_APPLY', false),

        /*
         | H2915 — КОГОРТА ДЕМОНА ФАЙЛОМ. Путь относительно storage/app
         | (абсолютный тоже принимается). Формат тот же, что у --users-file:
         | user_id или email по одному в строке, `#` — комментарий.
         |
         | Зачем. H2899 заглушил авто-выдачу, потому что правило отбора демона
         | не знает про давность и видит 923 человека против 372 в когорте,
         | которую документы называют «350». Но заглушённый демон — это пауза,
         | а не решение: бесплатный уровень задуман ЕЖЕМЕСЯЧНЫМ, у каждого свой
         | цикл от даты его гранта. Файл возвращает демону работу, не возвращая
         | ему право решать: список пишет человек, демон доставляет.
         |
         | ФАЙЛ ЖИВЁТ В storage/app, А НЕ В /root. Планировщик крутится под
         | www-data (crontab www-data → systema-schedule-run.sh), и файл в /root
         | ему недоступен — демон падал бы каждую ночь. Проверено на проде
         | 16-08-2026: `sudo -u www-data test -r /root/...` → нет.
         |
         | Пусто = поведение H2899: авто-подбор, писать нельзя без
         | FREE_TIER_DAEMON_APPLY.
         */
        'cohort_file' => env('FREE_TIER_COHORT_FILE', 'membership/free_tier_cohort.txt'),
    ],

    /*
     | H5823 — последовательность напоминаний о продлении членства.
     | Продление РУЧНОЕ, период кончается, демон снимает право — воронка
     | продлений протекает именно здесь. Напоминаем ДО отсечки и один раз
     | в грейсе («продлить ещё можно без разрыва доступа»).
     |
     | renewal_stages: имя стадии → сколько ДНЕЙ до ends_at напоминать
     | (отрицательное = ПОСЛЕ ends_at, внутри грейса). Пусто = последовательность
     | выключена, демон молчит.
     |
     | renewal_texts: RU-текст стадии; плейсхолдеры {name}, {ends_date},
     | {tier}, {pay_link}. Тексты правятся конфигом без релиза.
     */
    'renewal_stages' => [
        'd7' => 7,
        'd3' => 3,
        'd0' => 0,
        'grace1' => -1,
    ],

    'renewal_texts' => [
        'd7' => "Намасте, {name}!\n\nВаша подписка {tier} на samskrte.ru оплачена до {ends_date}. Через 7 дней доступ к материалам будет приостановлен.\n\nПродлить можно сейчас в пару кликов — доступ продолжится без разрыва: {pay_link}\n\nЕсли уже продлили или решили не продлевать — просто проигнорируйте это сообщение.",
        'd3' => "Намасте, {name}!\n\nНапоминаем: подписка {tier} заканчивается {ends_date} — через 3 дня.\n\nПродлить и сохранить доступ без разрыва: {pay_link}\n\nЕсли уже продлили — просто проигнорируйте это сообщение.",
        'd0' => "Намасте, {name}!\n\nСегодня последний день подписки {tier} — доступ к материалам приостановится в конце дня.\n\nПродлить сейчас: {pay_link}\n\nЕсли уже продлили — просто проигнорируйте это сообщение.",
        'grace1' => "Намасте, {name}!\n\nПодписка {tier} закончилась {ends_date}, но доступ к материалам пока ещё открыт — есть время продлить без разрыва.\n\nПродлить: {pay_link}\n\nЕсли решили не продлевать — просто проигнорируйте это сообщение, доступ закроется сам.",
        // Запасная стадия на случай добавления имени в renewal_stages без текста.
        'default' => "Намасте, {name}!\n\nПодписка {tier} оплачена до {ends_date}. Продлить: {pay_link}\n\nЕсли уже продлили — просто проигнорируйте это сообщение.",
    ],

    /*
     | 14-12-2026: маржинальность блока 13+ курса Бюлера для ВСЕХ учеников.
     | Платёж «Шикши» или «Ария» должен быть реально оплачен до deadline;
     | одного активного периода мало, если он заведён позже срока.
     | 23-12-2026 (решение MG): активный промо-триал «Шикши» (source=promo_trial)
     | тоже достаточен для оплаты блока 13+ — как оплаченный вовремя план.
     | Срок — в app.timezone.
     */
    'buhler_block_gate' => [
        'min_block' => max(1, (int) env('BUHLER_BLOCK_GATE_MIN_BLOCK', 13)),
        'deadline' => (string) env('BUHLER_BLOCK_GATE_DEADLINE', '2026-12-19 23:59:59'),
    ],

    /*
     | 14-12-2026: «Арий» 5000 ₽/мес НЕ открывает все 52 курса полки.
     | Архив — только явный ограниченный список флагманов; редактируется
     | списком slug в MEMBERSHIP_TOP_ARCHIVE_SLUGS. Пустой список = ни одного.
     */
    'top_archive' => [
        // Арий 5000 ₽/мес открывает НЕ всю полку (52 курса), а явный список.
        // Дефолт — курсы полки с реальными записями; проверять на проде через
        // Course::where('club_included', 1) перед изменением.
        'course_slugs' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'MEMBERSHIP_TOP_ARCHIVE_SLUGS',
            'osnovy-aiurvedy-ocno,grammatika-po-biulleru-gr27,grammatika-po-kocerginoi-gr51,logika-2024'
        ))))),
    ],
];
