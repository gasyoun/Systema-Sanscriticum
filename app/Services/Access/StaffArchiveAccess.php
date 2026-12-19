<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\User;
use App\Support\Roles;

/**
 * Доступ персонала ко всему архиву — флаг features.staff_archive_access
 * (STAFF_ARCHIVE_ACCESS, default OFF: поведение как до правки).
 *
 * Когда флаг включён, admin-подобный персонал (super_admin / admin) смотрит
 * кабинет как член каждой группы каждого активного курса: курс открывается без
 * членства в группе, уроки — без оплат и грантов. Одним правилом покрыты
 * страница курса, плеер, ворота записи, LessonGate (стенограмма, материалы,
 * файлы ДЗ, телеметрия), API кабинета, «отметить пройденным», заметка, сдача ДЗ,
 * список курсов в кабинете и «Библиотеке». Будущие курсы и уроки подпадают сами.
 *
 * Что флаг НЕ делает:
 *  - не пишет ни оплат, ни грантов — getUserUnlockedTariffs() остаётся правдой о
 *    платежах (чек-аут на нулевом тарифе не решит, что «доступ уже есть»), поэтому
 *    ключ 'full' подставляется только в гейтах просмотра через lessonKeys();
 *  - не обходит видимость курсов: выключенный курс (is_active = false) так же
 *    закрыт на странице курса и в списках кабинета, как и остальным; урок-сирота
 *    без курса не открывается никому;
 *  - не расширяет роли: manager / accountant / teacher остаются при своих правах.
 */
final class StaffArchiveAccess
{
    public static function enabled(): bool
    {
        return (bool) config('features.staff_archive_access', false);
    }

    public static function allows(mixed $user): bool
    {
        return $user instanceof User
            && in_array($user->role, Roles::adminLike(), true)
            && self::enabled();
    }

    /**
     * Ключ, открывающий персоналу любой урок: 'full' входит в unlockingKeys()
     * каждого урока. null — флаг выключен или роль не админ-подобная, тогда
     * вызывающий считает оплаченные ключи как раньше.
     *
     * @return list<string>|null
     */
    public static function lessonKeys(mixed $user): ?array
    {
        return self::allows($user) ? ['full'] : null;
    }
}
