<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Payment;
use App\Models\User;
use App\Services\Reconciliation\RefundAccessPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

final class PaidShikshaEligibility
{
    public function __construct(
        private readonly ClubEntitlement $entitlement,
        private readonly ClubMembershipService $payments,
    ) {}

    public function confirms(User $user): bool
    {
        if (! $this->entitlement->enabled() || ! Schema::hasColumn('club_memberships', 'tier_code')) {
            return false;
        }

        $now = now();

        return ClubMembership::query()
            ->where('user_id', $user->id)
            ->whereIn('tier_code', ThreeTierOffer::SOLD_TIERS)
            ->where('source', ClubMembership::SOURCE_OFFER_PAYMENT)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->whereHas('payment', fn (Builder $q) => RefundAccessPolicy::excludeRefundedAccess(
                $q->where('user_id', $user->id)->where('amount', '>', 0)->paid()->real()
            ))
            ->with('payment')
            ->get()
            ->contains(fn (ClubMembership $period): bool => $period->payment instanceof Payment
                && $this->payments->isClubPayment($period->payment)
                // H8790: old Club orders can share the same SKU and settle after rollout.
                && ($period->payment->claim_meta['membership_offer'] ?? null) === true
                // This supplement is for these two H8790 products, not the general rank ladder.
                && in_array($period->tier_code, [MembershipTier::Club, MembershipTier::Top], true)
                && in_array($period->term_months, ThreeTierOffer::TERMS, true)
                && $period->payment->tariff === "membership_{$period->tier_code->value}_{$period->term_months}m"
                // The global refund enforcement flag may be off. This paid-only
                // resource must still exclude a fully refunded linked purchase.
                && ! app(RefundAccessPolicy::class)->legacyIsFull($period->payment, null));

    }
}
