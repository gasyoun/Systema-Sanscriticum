<?php

declare(strict_types=1);

namespace App\Support\MiniApp;

/**
 * Платформа, из которой запущено мини-приложение.
 * value = ключ во входных данных, сессии и таблице mini_app_launches.
 */
enum Platform: string
{
    case Telegram = 'tg';
    case Vk = 'vk';
    case Max = 'max';

    /** Колонка users.*, куда пишется внешний id этой платформы. */
    public function column(): string
    {
        return match ($this) {
            self::Telegram => 'telegram_id',
            self::Vk => 'vk_id',
            self::Max => 'max_user_id',
        };
    }

    /** Значение provider в social_accounts для этой платформы. */
    public function socialProvider(): string
    {
        return match ($this) {
            self::Telegram => 'telegram',
            self::Vk => 'vkontakte',
            self::Max => 'max',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Telegram => 'Telegram',
            self::Vk => 'VK',
            self::Max => 'MAX',
        };
    }
}
