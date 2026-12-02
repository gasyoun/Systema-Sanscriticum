<?php

declare(strict_types=1);

/*
 * kula26 — запуск клубных тарифов с 1 декабря 2026 года (H8761):
 * - 1 → /login (Чандала / free, 0 ₽)
 * - 2 → /checkout/5038 (Шикша / club, 2 000 ₽/мес)
 * - 3 → /klub (Арий / top, 5 000 ₽/мес; временно на витрину /klub до активации отдельного чекаута Top в Filament)
 * - 4 → /klub (общая витрина и сравнение тарифов)
 *
 * Покрывает собственные каналы (ors, mg, samskrtam, inst) по правилу
 * раздельной атрибуции площадок (UTM-стандарт 12-09-2026).
 */

$kula26Campaign = 'membership_dec_2026';
$kula26Destinations = [
    '1' => '/login',
    '2' => '/checkout/5038',
    '3' => '/klub',
    '4' => '/klub',
];

foreach (['ors', 'mg', 'samskrtam', 'inst'] as $kula26Channel) {
    foreach ($kula26Destinations as $kula26Creative => $kula26Destination) {
        $links["kula26-{$kula26Channel}-{$kula26Creative}"] = [
            'destination' => $kula26Destination,
            'utm' => [
                'utm_source' => $channels[$kula26Channel]['source'],
                'utm_medium' => $channels[$kula26Channel]['medium'],
                'utm_campaign' => $kula26Campaign,
                'utm_content' => "kula26_{$kula26Creative}",
                'utm_term' => 'membership',
            ],
        ];
    }
}
