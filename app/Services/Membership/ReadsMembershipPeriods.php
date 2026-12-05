<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * H8790 mechanical extraction: membership-period reads lifted verbatim out of
 * ClubEntitlement to keep that class under the repository file-size limit.
 * Behaviour and signatures are unchanged; these are the private period helpers
 * that ClubEntitlement's public API calls.
 */
trait ReadsMembershipPeriods
{
    /**
     * Pre-offer H2744 resolver, kept intact for the default-off contour.
     * Independent of features.club_membership and of the offer cancellation
     * rules; includes the missing tier_code failsafe.
     */
    private function legacyStoredActiveTierFor(User $user): ?MembershipTier
    {
        $query = ClubMembership::query()
            ->where('user_id', $user->id)
            ->active();

        if (! (bool) config('features.membership_tiered', false)
            || ! Schema::hasColumn('club_memberships', 'tier_code')) {
            return $query->exists() ? MembershipTier::Club : null;
        }

        $memberships = $query->get(['tier_code']);

        if ($memberships->isEmpty()) {
            return null;
        }

        $tier = $memberships
            ->map(fn (ClubMembership $membership) => $membership->tier_code)
            ->filter(fn ($value) => $value instanceof MembershipTier)
            ->sortByDesc(fn (MembershipTier $value) => $value->rank())
            ->first();

        if ($tier === MembershipTier::Top && ! (bool) config('features.membership_top', false)) {
            $tier = MembershipTier::Club;
        }

        return $tier;
    }

    /**
     * Живые периоды, дающие право, по отдельности — не «максимальный ранг».
     *
     * @return Collection<int, ClubMembership>
     */
    private function entitlingMembershipsFor(User $user): Collection
    {
        if (! $this->enabled()) {
            return ClubMembership::query()->whereRaw('1 = 0')->get();
        }

        if (! $this->tierColumnsAvailable()) {
            return ClubMembership::query()
                ->where('user_id', $user->id)
                ->active()
                ->get();
        }

        return ClubMembership::query()
            ->where('user_id', $user->id)
            ->active()
            ->get(['payment_id', 'tier_code', 'ends_at', 'renewal_cancelled_at', 'source'])
            ->reject(fn (ClubMembership $membership) => $this->offerCancellationReachedEndsAt($membership))
            ->values();
    }

    /** @return list<MembershipTier> */
    private function entitlingTiersFor(User $user): array
    {
        if (! $this->tierColumnsAvailable()) {
            return $this->entitlingMembershipsFor($user)->isEmpty() ? [] : [MembershipTier::Club];
        }

        $tiers = [];

        foreach ($this->entitlingMembershipsFor($user) as $membership) {
            $tier = $membership->tier_code;

            if ($tier instanceof MembershipTier) {
                $tiers[$tier->value] = $tier;
            }
        }

        return array_values($tiers);
    }

    private function tierColumnsAvailable(): bool
    {
        return (bool) config('features.membership_tiered', false)
            && Schema::hasColumn('club_memberships', 'tier_code');
    }

    /**
     * H8790: для утверждённого предложения отменённый платный период Шикши/Ария
     * даёт права ровно до ends_at — без трёхдневного грейса. Грейс остаётся
     * легаси-семантикой (и всем тирам при выключенном флаге предложения).
     * Смотрим только на период, оплаченный по сетке предложения; истечение
     * строк по-прежнему снимает отдельный демон.
     */
    private function offerCancellationReachedEndsAt(ClubMembership $membership): bool
    {
        if (! app(ThreeTierOffer::class)->enabled()) {
            return false;
        }

        if ($membership->renewal_cancelled_at === null) {
            return false;
        }

        if ($membership->ends_at === null || $membership->ends_at->isFuture()) {
            return false;
        }

        $tier = $membership->tier_code;

        if (! in_array($tier, [MembershipTier::Club, MembershipTier::Top], true)) {
            return false;
        }

        return $this->periodWasBoughtFromOffer($membership, $tier);
    }

    private function periodWasBoughtFromOffer(ClubMembership $membership, MembershipTier $tier): bool
    {
        // Durable checkout-origin marker written at fulfilment; no amount/date guessing.
        return $membership->source === ClubMembership::SOURCE_OFFER_PAYMENT
            && in_array($tier, [MembershipTier::Club, MembershipTier::Top], true);
    }

    /**
     * Архивное право подписки (записи + полка архивных курсов).
     */
    private function archiveEntitlementFor(User $user): bool
    {
        $offerOn = app(ThreeTierOffer::class)->enabled();

        foreach ($this->entitlingMembershipsFor($user) as $membership) {
            $tier = $this->tierColumnsAvailable()
                ? $membership->tier_code
                : MembershipTier::Club;

            if ($tier === MembershipTier::Standard || $tier === MembershipTier::Professional) {
                return true;
            }

            if ($tier === MembershipTier::Top) {
                return true;
            }

            // Шикша: по утверждённому предложению архив — только у Ария.
            // Период, проданный до контура (source=payment), сохраняет архив.
            if ($tier === MembershipTier::Club
                && (! $offerOn || $membership->source === ClubMembership::SOURCE_PAYMENT)) {
                return true;
            }
        }

        return false;
    }
}
