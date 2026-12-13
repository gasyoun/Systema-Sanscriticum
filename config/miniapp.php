<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Мини-приложение «самскрте» (Telegram / VK / MAX)
    |--------------------------------------------------------------------------
    |
    | Общий рубильник — features.mini_app (MINIAPP_ENABLED). Здесь — параметры
    | проверки подписей запуска и по-платформенные ключи/токены.
    |
    | Секреты живут ТОЛЬКО в .env. Ничего из этого не хардкодится в коде.
    */

    // Свежесть auth_date запуска, секунд. Просроченный payload не принимается.
    'launch_ttl' => (int) env('MINIAPP_LAUNCH_TTL', 3600),

    // Время жизни запасного токена сессии (cookie в WebView теряется), минуты.
    'token_ttl_minutes' => (int) env('MINIAPP_TOKEN_TTL_MINUTES', 43200),

    'tg' => [
        'enabled' => (bool) env('MINIAPP_TG', true),
        // Токен кабинет-бота: свой или существующий STUDENT_TELEGRAM_BOT_TOKEN.
        'bot_token' => env('MINIAPP_TG_BOT_TOKEN') ?: env('STUDENT_TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('MINIAPP_TG_BOT_USERNAME') ?: env('STUDENT_TELEGRAM_BOT_USERNAME'),
    ],

    'vk' => [
        'enabled' => (bool) env('MINIAPP_VK', false),
        'app_id' => env('VK_MINIAPP_APP_ID'),
        // «Защищённый ключ» из настроек мини-приложения VK (не OAuth-secret).
        'secure_key' => env('VK_MINIAPP_SECURE_KEY'),
    ],

    'max' => [
        'enabled' => (bool) env('MINIAPP_MAX', false),
        // Пусто → токен существующего MAX-бота из MarketingSetting (max_bot_token).
        'bot_token' => env('MAX_MINIAPP_BOT_TOKEN'),
        'bot_username' => env('MAX_MINIAPP_BOT_USERNAME'),
    ],
];
