<?php

declare(strict_types=1);

/*
 * klub26 — запуск клубных тарифов с 1 декабря 2026 года (H8761):
 * - free → /login (бесплатный вход в кабинет, тариф «Свободный», 0 ₽)
 * - club → /checkout/5038 (Клуб / Максимальный — месяц, 2 000 ₽/мес)
 * - top → /klub (Высокий доступ / Top, 5 000 ₽/мес; временно на витрину /klub до создания активного чекаута Top в Filament)
 * - p → /klub (общая витрина и сравнение тарифов)
 *
 * Покрывает собственные каналы (ors, mg, samskrtam, inst) по правилу
 * раздельной атрибуции площадок (UTM-стандарт 12-09-2026).
 */

$klub26Campaign = 'membership_dec_2026';
$klub26Destinations = [
    'free' => '/login',
    'club' => '/checkout/5038',
    'top' => '/klub',
    'p' => '/klub',
];

foreach (['ors', 'mg', 'samskrtam', 'inst'] as $klub26Channel) {
    foreach ($klub26Destinations as $klub26Creative => $klub26Destination) {
        $links["klub26-{$klub26Channel}-{$klub26Creative}"] = [
            'destination' => $klub26Destination,
            'utm' => [
                'utm_source' => $channels[$klub26Channel]['source'],
                'utm_medium' => $channels[$klub26Channel]['medium'],
                'utm_campaign' => $klub26Campaign,
                'utm_content' => "klub26_{$klub26Creative}",
                'utm_term' => 'membership',
            ],
        ];
    }
}
