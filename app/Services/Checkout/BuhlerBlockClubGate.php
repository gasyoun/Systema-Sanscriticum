<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * 14-12-2026: блоки 13+ курса Бюлера не продаём никому из учеников потока,
 * пока не оплачена «Шикша» или «Арий» до 19.12.2026. Иначе блок уходит в минус.
 * 23-12-2026 (решение MG): активный промо-триал «Шикши» (source=promo_trial,
 * без payment_id) тоже открывает оплату блока 13+ — как и оплаченный вовремя
 * план. Триал действует по своим датам (ClubMembership::active()).
 *
 * Правило привязано к slug курса и порогу блока, а НЕ к одному студенту.
 * Подарки не трогает: даритель доступ к блоку не получает.
 * Рубль/тир НЕ угадываем — ищем реально оплаченный платёж на клубном курсе
 * с ключом membership_club_Nm / membership_top_Nm / club_Nm и живой период
 * ClubMembership уровня Club или Top; либо активный промо-триал того же тира.
 */
final class BuhlerBlockClubGate
{
    public function guard(?User $user, Tariff $tariff, bool $isGift = false): void
    {
        $refusal = $this->refusal($user, $tariff, $isGift);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['tariff_id' => $refusal]);
        }
    }

    /**
     * Причина отказа или null, если тариф студенту продаётся. Тот же расчёт,
     * что в guard(), только без исключения: кабинету нужно показать пояснение
     * вместо кнопки, которая молча возвращает назад (17-12-2026).
     */
    public function refusal(?User $user, Tariff $tariff, bool $isGift = false): ?string
    {
        if ($isGift || ! (bool) config('features.buhler_block_club_gate')) {
            return null;
        }

        if ($user === null) {
            return null;
        }

        $course = $tariff->course;
        if (! $course instanceof Course || $course->slug !== BuhlerLessonPages::COURSE_SLUG) {
            return null;
        }

        if (! $this->unlocksFromMinBlock($tariff)) {
            return null;
        }

        if ($this->hasTimelyPaidPlan($user)) {
            return null;
        }

        return 'Сначала оплатите подписку «Шикша» или «Арий» до 19.12.2026 или активируйте промо-триал «Шикша» — только после этого открывается оплата блока 13 и следующих блоков Бюлера.';
    }

    private function unlocksFromMinBlock(Tariff $tariff): bool
    {
        $min = max(1, (int) config('membership.buhler_block_gate.min_block', 13));
        $type = (string) $tariff->type;

        return match ($type) {
            'block' => $tariff->block_half === null
                && $tariff->block_number !== null
                && (int) $tariff->block_number >= $min,
            'bundle' => $tariff->end_block !== null && (int) $tariff->end_block >= $min,
            'full' => true,
            default => false,
        };
    }

    private function hasTimelyPaidPlan(User $user): bool
    {
        if ($this->hasActivePromoTrial($user)) {
            return true;
        }

        // created_at пишется Eloquent в app.timezone (Europe/Moscow). Дедлайн
        // тоже должен остаться в ней, без ->utc(): иначе срок сдвигается на 3 часа.
        $deadline = Carbon::parse(
            (string) config('membership.buhler_block_gate.deadline', '2026-12-19 23:59:59'),
            (string) config('app.timezone', 'Europe/Moscow'),
        );

        $clubCourseId = Course::query()
            ->where('slug', (string) config('membership.club.course_slug', 'club'))
            ->value('id');

        if ($clubCourseId === null) {
            return false;
        }

        $paid = Payment::query()
            ->where('user_id', $user->id)
            ->where('course_id', (int) $clubCourseId)
            ->paid()
            ->real()
            ->where('created_at', '<=', $deadline)
            ->where(function ($query): void {
                $query->where('tariff', 'like', 'membership_club_%m')
                    ->orWhere('tariff', 'like', 'membership_top_%m')
                    ->orWhere('tariff', 'like', 'club_%m');
            })
            ->pluck('id');

        if ($paid->isEmpty()) {
            return false;
        }

        return ClubMembership::query()
            ->where('user_id', $user->id)
            ->whereIn('payment_id', $paid->all())
            ->active()
            ->where(function ($query): void {
                $query->whereIn('tier_code', [MembershipTier::Club->value, MembershipTier::Top->value])
                    ->orWhereNull('tier_code');
            })
            ->exists();
    }

    /**
     * Промо-триал «Шикши» даёт право на оплату блока 13+, хотя платежа и
     * payment_id у него нет. Смотрим те же даты, что и ClubEntitlement::active().
     */
    private function hasActivePromoTrial(User $user): bool
    {
        return ClubMembership::query()
            ->where('user_id', $user->id)
            ->where('source', ClubMembership::SOURCE_PROMO_TRIAL)
            ->active()
            ->where(function ($query): void {
                $query->whereIn('tier_code', [MembershipTier::Club->value, MembershipTier::Top->value])
                    ->orWhereNull('tier_code');
            })
            ->exists();
    }
}
