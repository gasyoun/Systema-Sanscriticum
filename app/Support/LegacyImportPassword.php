<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Старый CSV-импорт ставил всем новым студентам один и тот же пароль.
 * Вход с этим паролем больше не открывает сессию: иначе любой, кто знает
 * email импортированного студента, входит в его кабинет.
 */
final class LegacyImportPassword
{
    public const MESSAGE = 'Этот пароль больше не действует. Восстановите доступ через восстановление пароля.';

    public static function matches(string $password): bool
    {
        return hash_equals('sanskrit108', $password);
    }
}
