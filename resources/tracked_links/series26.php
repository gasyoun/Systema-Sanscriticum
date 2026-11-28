<?php

declare(strict_types=1);

/*
 * series26 — ключи карточек курсов для постов серий (НЕДЕЛЯ В ГРУППАХ,
 * ЛОВУШКА, СЛОВО С ИСТОРИЕЙ, ВОПРОС ИЗ КЛАССА; канон постов D8/D12,
 * H8643): якорь — название курса в строке о доступе, креатив p —
 * читательское действие поста, страница курса (как sl25-inst-p). Один ключ
 * на курс и канал: inst — @institutsanskrita (D20), samskrtam — @samskrtamru,
 * ors — «Оповещения санскритян»; ключ площадки не переиспользуется на другой
 * (UTM-стандарт 12-09-2026). Тело слота календаря одно на все площадки
 * кросспоста — в посте стоит ключ первой TG-площадки слота. Посты переписаны
 * под канон 28-11-2026 (Uprava reports/DECISIONS_SAMSKRTAMRU_TRAP_POST_GRILL_
 * ROUND5_28-11-2026.md, ROUND6_29-11-2026.md).
 *
 * vas26/syn26/san26/up26 — кампании своих волн (campaign, term и префикс
 * utm_content как в модулях кампаний); -ors-p у vas26/syn26/up26 сминчен там
 * и здесь не переопределяется; у san26 креатив p новый. Карточки Гиты и
 * групп Кочергиной кампаний пока не имеют — ключей нет, имена за MG.
 */

$series26Courses = [
    'vas26' => [
        'campaign' => 'vasishtha_open_oct_2026',
        'term' => 'slow_reading',
        'content' => 'vas26',
        'destination' => '/k/yoga-vasistha',
        'channels' => ['inst', 'samskrtam'],
    ],
    'syn26' => [
        'campaign' => 'syntax_open_oct_2026',
        'term' => 'advanced',
        'content' => 'syn26',
        'destination' => '/k/sintaksis-sanskrita',
        'channels' => ['inst', 'samskrtam'],
    ],
    'san26' => [
        'campaign' => 'sankhya_kurs_oct_2026',
        'term' => 'philosophy',
        'content' => 'san26',
        'destination' => '/k/filosofiia-sankhi',
        'channels' => ['ors', 'inst', 'samskrtam'],
    ],
    'up26' => [
        'campaign' => 'upanishady_webinar_oct_2026',
        'term' => 'philosophy',
        'content' => 'u26',
        'destination' => '/k/tolkovaniia-upanisad-2-potok-2026',
        'channels' => ['inst', 'samskrtam'],
    ],
];

foreach ($series26Courses as $series26Slug => $series26Course) {
    foreach ($series26Course['channels'] as $series26Channel) {
        $links["{$series26Slug}-{$series26Channel}-p"] = [
            'destination' => $series26Course['destination'],
            'utm' => [
                'utm_source' => $channels[$series26Channel]['source'],
                'utm_medium' => $channels[$series26Channel]['medium'],
                'utm_campaign' => $series26Course['campaign'],
                'utm_content' => "{$series26Course['content']}_p",
                'utm_term' => $series26Course['term'],
            ],
        ];
    }
}
