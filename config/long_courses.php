<?php

declare(strict_types=1);

/*
 | H8796 (рулинг MG 03-12-2026) — поквартальная (−5%) и годовая (−15%)
 | оплата на длинных («вечных», не кратких) курсах школы с гейтом права
 | на скидку по активной подписке:
 |   - 3 мес (−5%)  — активная подписка не ниже 2 000 ₽/мес (club / «Шикша» и выше)
 |   - 12 мес (−15%) — активная подписка не ниже 5 000 ₽/мес (top / «Арий»)
 */
return [
    'terms' => [
        1 => [
            'months' => 1,
            'discount_percent' => 0,
            'min_monthly_price' => 0,
            'tier_label' => null,
            'label' => '1 мес',
            'cta' => 'Оплатить 1 месяц',
        ],
        3 => [
            'months' => 3,
            'discount_percent' => 5,
            'min_monthly_price' => 2000,
            'tier_label' => 'Шикша',
            'label' => '3 мес (−5%)',
            'cta' => 'Оплатить 3 месяца',
        ],
        12 => [
            'months' => 12,
            'discount_percent' => 15,
            'min_monthly_price' => 5000,
            'tier_label' => 'Арий',
            'label' => '12 мес (−15%)',
            'cta' => 'Оплатить 12 месяцев',
        ],
    ],

    'courses' => [
        'kochergina' => [
            'label' => 'Грамматика санскрита по Кочергиной',
            'exact_slugs' => ['grammatika-gasuns-2026'],
            'slug_prefixes' => ['grammatika-po-kocerginoi-'],
            'exclude_slugs' => ['kochergina-kanva-fakstura-proby-h4648'],
        ],
        'buhler' => [
            'label' => 'Грамматика санскрита по Бюлеру',
            'exact_slugs' => [],
            'slug_prefixes' => ['grammatika-po-biulleru-'],
            'exclude_slugs' => [],
        ],
        'leitan_syntax' => [
            'label' => 'Синтаксис санскрита (Лейтан)',
            'exact_slugs' => ['sintaksis-sanskrita'],
            'slug_prefixes' => [],
            'exclude_slugs' => [],
        ],
        'leitan_yoga_vasistha' => [
            'label' => 'Медленное чтение Йога-васиштхи (Лейтан)',
            'exact_slugs' => ['yoga-vasistha'],
            'slug_prefixes' => [],
            'exclude_slugs' => [],
        ],
        'ivan_bhagavadgita' => [
            'label' => 'Бхагавадгита от Ивана',
            'exact_slugs' => [],
            'slug_prefixes' => ['izbrannye-glavy-iz-bxagavadgity-'],
            'exclude_slugs' => ['izbrannye-glavy-iz-bxagavadgity-v-zapisi'],
        ],
    ],
];
