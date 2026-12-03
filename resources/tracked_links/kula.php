<?php

declare(strict_types=1);

/*
 * kula — запуск клубных тарифов с 1 декабря 2026 года (H8761):
 * - 1 → /login (Чандала / free, 0 ₽)
 * - 2 → /checkout/5038 (Шикша / club, 2 000 ₽/мес)
 * - 3 → /klub (Арий / top, 5 000 ₽/мес; временно на витрину /klub до активации отдельного чекаута Top в Filament)
 * - 4 → /klub (общая витрина и сравнение тарифов)
 *
 * Покрывает собственные каналы (ors, mg, samskrtam, inst) по правилу
 * раздельной атрибуции площадок (UTM-стандарт 12-09-2026).
 */

$kulaCampaign = 'membership_dec_2026';
$kulaDestinations = [
    '1' => '/login',
    '2' => '/checkout/5038',
    '2q' => '/checkout/5039',
    '2y' => '/checkout/5040',
    '3' => '/klub',
    '4' => '/klub',
];

foreach (['ors', 'mg', 'samskrtam', 'inst'] as $kulaChannel) {
    foreach ($kulaDestinations as $kulaCreative => $kulaDestination) {
        $links["kula-{$kulaChannel}-{$kulaCreative}"] = [
            'destination' => $kulaDestination,
            'utm' => [
                'utm_source' => $channels[$kulaChannel]['source'],
                'utm_medium' => $channels[$kulaChannel]['medium'],
                'utm_campaign' => $kulaCampaign,
                'utm_content' => "kula_{$kulaCreative}",
                'utm_term' => 'membership',
            ],
        ];
    }
}
