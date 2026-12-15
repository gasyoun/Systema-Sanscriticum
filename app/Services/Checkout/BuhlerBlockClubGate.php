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
 *
 * Правило привязано к slug курса и порогу блока, а НЕ к одному студенту.
 * Подарки не трогает: даритель доступ к блоку не получает.
 * Рубль/тир НЕ угадываем — ищем реально оплаченный платёж на клубном курсе
 * с ключом membership_club_Nm / membership_top_Nm / club_Nm и живой период
 * ClubMembership уровня Club или Top.
 */
final class BuhlerBlockClubGate
{
    public function guard(?User $user, Tariff $tariff, bool $isGift = false): void
    {
        if ($isGift || ! (bool) config('features.buhler_block_club_gate')) {
            return;
        }

        if ($user === null) {
            return;
        }

        $course = $tariff->course;
        if (! $course instanceof Course || $course->slug !== BuhlerLessonPages::COURSE_SLUG) {
            return;
        }

        if (! $this->unlocksFromMinBlock($tariff)) {
            return;
        }

        if ($this->hasTimelyPaidPlan($user)) {
            return;
        }

        throw ValidationException::withMessages([
            'tariff_id' => 'Сначала оплатите подписку «Шикша» или «Арий» до 19.12.2026 — только после этого открывается оплата блока 13 и следующих блоков Бюлера.',
        ]);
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
        $deadline = Carbon::parse(
            (string) config('membership.buhler_block_gate.deadline', '2026-12-19 23:59:59'),
            (string) config('app.timezone', 'Europe/Moscow'),
        )->utc();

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
}
