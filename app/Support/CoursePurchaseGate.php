<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Course;
use App\Models\Tariff;

/**
 * Архивный курс (is_active=false) закрыт в кабинете даже у купившего.
 * Новая продажа такого курса берёт деньги и не открывает страницу курса.
 * Исключение: ждун в статусе payment_open — курс ещё не запущен и обычно
 * выключен, а оплата уже открыта. Скрытый, но активный курс продаётся
 * по прямой ссылке куратора, как и раньше.
 */
final class CoursePurchaseGate
{
    public static function allows(?Course $course): bool
    {
        return $course === null || $course->allowsPurchase();
    }

    public static function abortUnlessTariff(Tariff $tariff): void
    {
        $tariff->loadMissing('course');

        abort_unless(
            self::allows($tariff->course),
            404,
            'Курс недоступен для покупки.',
        );
    }

    public static function abortUnlessCourse(Course $course): void
    {
        abort_unless(
            $course->allowsPurchase(),
            404,
            'Курс недоступен для покупки.',
        );
    }
}
