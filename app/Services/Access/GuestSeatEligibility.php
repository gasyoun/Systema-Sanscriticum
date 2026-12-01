<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\Payment;
use App\Models\User;

/**
 * Кто имеет право на самозапись гостевого места (01-12-2026).
 *
 * Рулинг: «Бесплатное знакомство» — привилегия тех, кто уже покупал курсы
 * школы. Студент, пришедший только на бесплатные материалы (открытые эфиры,
 * бесплатные курсы, нулевые записи «Записался»), блок не видит: иначе
 * бесплатное занятие чужого курса превращается в обход платного входа.
 *
 * «Покупал курс» = есть хотя бы один РЕАЛЬНЫЙ (не «под обещание») платёж со
 * статусом paid/success и НЕНУЛЕВОЙ суммой, привязанный к курсу. Отсюда
 * автоматически выпадают бесплатные курсы: денег за них не приходило, строка
 * либо отсутствует, либо нулевая. Служебные тарифы (депозит, пробное занятие,
 * возврат, выплата ЗП) покупкой курса не считаются — тот же список, что в
 * FreeTierLessonGranter::paidCourseIdsFor().
 *
 * Ручная выдача места менеджером этим правилом НЕ ограничена: в админке
 * решает человек, история платежей там не аргумент.
 *
 * Правило можно снять конфигом cross_course_access.require_paid_purchase
 * (env CROSS_COURSE_REQUIRE_PURCHASE) — тогда блок снова видят все студенты.
 */
final class GuestSeatEligibility
{
    /** Служебные тарифы: деньги по ним были, но курс не покупали. */
    private const NON_PURCHASE_TARIFFS = ['deposit', 'trial', 'Расход', 'salary_payout'];

    public function canSelfBook(User $user): bool
    {
        if (! (bool) config('cross_course_access.require_paid_purchase', true)) {
            return true;
        }

        return $this->hasPaidCoursePurchase($user);
    }

    /**
     * Был ли хоть один реальный платёж за курс с ненулевой суммой.
     * `payments.tariff` объявлен NOT NULL, поэтому NOT IN не теряет строк.
     */
    public function hasPaidCoursePurchase(User $user): bool
    {
        return Payment::query()
            ->where('user_id', $user->id)
            ->paid()
            ->real()
            ->whereNotNull('course_id')
            ->where('amount', '>', 0)
            ->whereNotIn('tariff', self::NON_PURCHASE_TARIFFS)
            ->exists();
    }
}
