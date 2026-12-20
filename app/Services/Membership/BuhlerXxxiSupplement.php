<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

final class BuhlerXxxiSupplement
{
    public const FILENAME = 'buhler-xxxi-paid-shiksha-supplement.pdf';

    public const PATH = 'paid-supplements/buhler-xxxi/'.self::FILENAME;

    public const READY = 'paid-supplements/buhler-xxxi/ready-v1';

    private const LESSON_TITLE = 'Урок XXXI — Имена числительные';

    public function __construct(
        private readonly ClubEntitlement $entitlement,
        private readonly ClubMembershipService $payments,
    ) {}

    public function lessonFor(?User $user): ?Lesson
    {
        if (! $user instanceof User || ! $this->entitlement->enabled()) {
            return null;
        }

        $disk = Storage::disk('local');

        if (! $disk->exists(self::READY) || ! $disk->exists(self::PATH) || ! Schema::hasColumn('club_memberships', 'tier_code')) {
            return null;
        }

        $now = now();
        $confirmed = ClubMembership::query()
            ->where('user_id', $user->id)
            ->where('tier_code', MembershipTier::Club->value)
            ->whereIn('source', [ClubMembership::SOURCE_PAYMENT, ClubMembership::SOURCE_OFFER_PAYMENT])
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->whereHas('payment', fn (Builder $q) => $q->where('user_id', $user->id)->where('amount', '>', 0)->paid()->real())
            ->with('payment')
            ->get()
            ->contains(fn (ClubMembership $period): bool => $period->payment instanceof Payment
                && $this->payments->isClubPayment($period->payment)
                && $this->payments->tierFor($period->payment) === MembershipTier::Club);

        if (! $confirmed) {
            return null;
        }

        $lessons = Lesson::query()
            ->where('title', self::LESSON_TITLE)
            ->where('is_published', true)
            ->whereHas('course', fn (Builder $q) => $q
                ->where('slug', BuhlerLessonPages::COURSE_SLUG)->where('is_active', true))
            ->with('course')
            ->limit(2)
            ->get();

        return $lessons->count() === 1 ? $lessons->first() : null;
    }
}
