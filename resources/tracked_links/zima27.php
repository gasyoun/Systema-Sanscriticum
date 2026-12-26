<?php

declare(strict_types=1);

/*
 * zima27 — бесплатный вебинар М. Ю. Гасунса «Можно ли выучить санскрит, если
 * у вас работа, семья и вы не лингвист?» (сб 16-01-2027 19:00 МСК; в расписании
 * — обзорное занятие гр. 65 «Грамматика по Кочергиной, суббота 09:00», старт
 * 23.01.27) и набор в саму группу 65. Креативы = гипотезы поста (канонический
 * словарь c/t/h/p): c — программа эфира, t — ведущий/формат, h — время/запись
 * ведут на лендинг записи /webinar-zima-2027; p — страница курса (как up26,
 * H6087) — на карточку гр. 65. 15-12-2026 слота «оплата» не было: карточки
 * курса у группы еще не существовало.
 *
 * yt/rt/vkv — описания рилсов кампании на YouTube Shorts, Rutube и VK Видео
 * (пары площадок как у rl): p — рилсы постов о наборе в группу, t — рилсы
 * постов о вебинаре.
 */

$zima27Campaign = 'sanskrit_zero_webinar_jan_2027';
$zima27Landing = '/webinar-zima-2027';
$zima27Group = '/k/grammatika-po-kocerginoi-gr65';

// Площадка => [креатив => страница]; ors/mg/inst/samskrtam берут пару из $channels.
$zima27Surfaces = [
    'ors' => [
        'c' => $zima27Landing,
        't' => $zima27Landing,
        'h' => $zima27Landing,
        'p' => $zima27Group,
    ],
    'mg' => ['c' => $zima27Landing, 'p' => $zima27Group],
    'inst' => ['c' => $zima27Landing, 'p' => $zima27Group],
    'samskrtam' => ['c' => $zima27Landing],
    'yt' => ['p' => $zima27Group, 't' => $zima27Landing],
    'rt' => ['p' => $zima27Group, 't' => $zima27Landing],
    'vkv' => ['p' => $zima27Group, 't' => $zima27Landing],
];
$zima27PlatformPairs = [
    'yt' => ['source' => 'youtube_shorts', 'medium' => 'shorts_description'],
    'rt' => ['source' => 'rutube', 'medium' => 'video_description'],
    'vkv' => ['source' => 'vk_video', 'medium' => 'video_description'],
];

foreach ($zima27Surfaces as $zima27Channel => $zima27Pages) {
    $zima27Pair = $zima27PlatformPairs[$zima27Channel] ?? $channels[$zima27Channel];

    foreach ($zima27Pages as $zima27Creative => $zima27Destination) {
        $links["zima27-{$zima27Channel}-{$zima27Creative}"] = [
            'destination' => $zima27Destination,
            'utm' => [
                'utm_source' => $zima27Pair['source'],
                'utm_medium' => $zima27Pair['medium'],
                'utm_campaign' => $zima27Campaign,
                'utm_content' => "z27_{$zima27Creative}",
                'utm_term' => 'beginner',
            ],
        ];
    }
}

$storyCampaigns['zima27'] = [
    'destination' => $zima27Landing,
    'utm_campaign' => $zima27Campaign,
    'utm_term' => 'beginner',
];
