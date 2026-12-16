<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\MembershipTier;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;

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
 * Подписка (решение владельца продукта): пакет Standard/2000 и выше тоже
 * открывает «Открытые уроки» — с МЕСЯЧНОЙ квотой на аккаунт
 * (membership.open_lessons.monthly_quota): 3 занятия на Стандарте, 6 на Топе.
 * Квота не отменяет правило «один курс — одно место».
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
        // Подписка Standard/2000 и выше — отдельное право с месячной квотой.
        if ($this->memberTier($user) instanceof MembershipTier) {
            return true;
        }

        if (! (bool) config('cross_course_access.require_paid_purchase', true)) {
            return true;
        }

        return $this->hasPaidCoursePurchase($user);
    }

    /**
     * Месячная квота гостевых занятий: подписчику — по тиру (Standard/2000 — 3,
     * Top/5000 — 6), без подписки — 1 в месяц на аккаунт
     * (cross_course_access.monthly_quota_without_subscription).
     * Вызывается только для уже допущенных (canSelfBook = true).
     */
    public function monthlyQuotaFor(User $user): int
    {
        $tier = $this->memberTier($user);

        if ($tier instanceof MembershipTier) {
            return (int) config("membership.open_lessons.monthly_quota.{$tier->value}", 0);
        }

        // Без подписки — 1 открытый урок в месяц на аккаунт.
        return (int) config('cross_course_access.monthly_quota_without_subscription', 1);
    }

    /**
     * Живой тир подписки, дающий «Открытые уроки»: Standard/2000 (rank 20) и
     * выше. Читаем через ClubEntitlement — он же учитывает флаги клуба,
     * трёхплановое предложение и истечение периода.
     */
    private function memberTier(User $user): ?MembershipTier
    {
        $tier = app(ClubEntitlement::class)->activeTierFor($user);

        return $tier instanceof MembershipTier && $tier->rank() >= MembershipTier::Club->rank()
            ? $tier
            : null;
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
