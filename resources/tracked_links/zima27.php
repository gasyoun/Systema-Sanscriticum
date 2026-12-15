<?php

declare(strict_types=1);

/*
 * zima27 — бесплатный вебинар М. Ю. Гасунса «Можно ли выучить санскрит, если
 * у вас работа, семья и вы не лингвист?» (сб 16-01-2027 19:00 МСК; в расписании
 * — обзорное занятие гр. 65 «Грамматика по Кочергиной, суббота 09:00», старт
 * 23.01.27). Все ключи ведут на лендинг записи /webinar-zima-2027. Слота
 * «оплата» нет: у группы еще нет карточки курса, лендинг обещает эфир без
 * записи на курс. Креативы = гипотезы поста: c — программа эфира, t — ведущий/
 * формат, h — время/запись (канонический словарь c/t/h, правило syn26).
 */

$zima27Campaign = 'sanskrit_zero_webinar_jan_2027';
$zima27Destination = '/webinar-zima-2027';

$zima27Creatives = [
    'ors' => ['c', 't', 'h'],
    'mg' => ['c'],
    'inst' => ['c'],
    'samskrtam' => ['c'],
];

foreach ($zima27Creatives as $zima27Channel => $zima27List) {
    foreach ($zima27List as $zima27Creative) {
        $links["zima27-{$zima27Channel}-{$zima27Creative}"] = [
            'destination' => $zima27Destination,
            'utm' => [
                'utm_source' => $channels[$zima27Channel]['source'],
                'utm_medium' => $channels[$zima27Channel]['medium'],
                'utm_campaign' => $zima27Campaign,
                'utm_content' => "z27_{$zima27Creative}",
                'utm_term' => 'beginner',
            ],
        ];
    }
}

$storyCampaigns['zima27'] = [
    'destination' => $zima27Destination,
    'utm_campaign' => $zima27Campaign,
    'utm_term' => 'beginner',
];
