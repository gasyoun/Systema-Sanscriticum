<?php

declare(strict_types=1);
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\CourseAccessWindow;
use App\Models\MembershipRenewalReminder;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\LadderV2;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * H8806 — read-only census for the first membership renewal / upgrade window.
 *
 * Run on the box (never writes, never sends, never charges):
 *
 *   php artisan tinker --execute="require 'tools/h8806_membership_window_census.php';"
 *
 * Prints aggregates only: no names, emails, handles or user ids above the
 * count level (152-FZ fence). Every number in
 * docs/RECEIPT_H8806_MEMBERSHIP_RENEWAL_WINDOW_06-12-2026.md is reproducible
 * from this file; re-run it on the recheck date instead of re-deriving SQL.
 *
 * Checked against prod 587ec258 (Laravel 13.44.1, PHP 8.3.35, config cached,
 * Europe/Moscow) on 06-12-2026 09:05 MSK.
 */
$now = Carbon::now();

if (! function_exists('h8806_bucket')) {
    /** Bucket a deadline into the reminder-sequence bands (days to end, whole days). */
    function h8806_bucket(?Carbon $d, Carbon $now): string
    {
        if ($d === null) {
            return 'forever/NULL';
        }

        $days = (int) $now->copy()->startOfDay()->diffInDays($d->copy()->startOfDay(), false);

        return match (true) {
            $days < 0 => 'past',
            $days <= 7 => 'd0-d7',
            $days <= 14 => 'd8-d14',
            $days <= 30 => 'd15-d30',
            $days <= 60 => 'd31-d60',
            default => 'd60+',
        };
    }
}

echo '## Pins'.PHP_EOL;
echo '- now: '.$now->toDateTimeString().' ('.config('app.timezone').')'.PHP_EOL;
echo '- app: Laravel '.app()->version().' / PHP '.PHP_VERSION.' / config cached: '.((int) app()->configurationIsCached()).PHP_EOL;
$flags = [
    'features.club_membership' => (int) (bool) config('features.club_membership'),
    'features.membership_advanced_features' => (int) (bool) config('features.membership_advanced_features'),
    'features.membership_top' => (int) (bool) config('features.membership_top'),
    'features.membership_three_tier_offer' => (int) (bool) config('features.membership_three_tier_offer'),
    'features.membership_renewal_reminders' => (int) (bool) config('features.membership_renewal_reminders'),
    'ladder_v2 active' => (int) app(LadderV2::class)->active(),
];
foreach ($flags as $k => $v) {
    echo "- {$k} = {$v}".PHP_EOL;
}
echo '- access_window.enabled_course_ids = '.json_encode(config('access_window.enabled_course_ids')).PHP_EOL;
echo '- membership.renewal_stages = '.json_encode(config('membership.renewal_stages')).PHP_EOL;
echo '- membership.capabilities = '.json_encode(config('membership.capabilities'), JSON_UNESCAPED_UNICODE).PHP_EOL;

// ---------------------------------------------------------------- surface A
echo PHP_EOL.'## Surface A — club/subscription periods (club_memberships)'.PHP_EOL;

$club = ClubMembership::query()->get([
    'id', 'tier_code', 'term_months', 'starts_at', 'ends_at', 'grace_until',
    'renewal_cancelled_at', 'revoked_at', 'source',
]);

$byTier = [];
$bySource = [];
$activeByTier = [];
$activeBuckets = [];
$active = 0;
$cancelled = 0;
$revoked = 0;
$graceAlivePastEnds = 0;

foreach ($club as $m) {
    $tier = $m->tier_code?->value ?? 'null';
    $byTier[$tier] = ($byTier[$tier] ?? 0) + 1;
    $bySource[(string) $m->source] = ($bySource[(string) $m->source] ?? 0) + 1;
    $cancelled += $m->renewal_cancelled_at !== null ? 1 : 0;
    $revoked += $m->revoked_at !== null ? 1 : 0;

    $live = $m->revoked_at === null && $m->grace_until !== null && $m->grace_until->isFuture();
    if (! $live) {
        continue;
    }
    $active++;
    $activeByTier[$tier] = ($activeByTier[$tier] ?? 0) + 1;
    $activeBuckets[h8806_bucket($m->ends_at, $now)] = ($activeBuckets[h8806_bucket($m->ends_at, $now)] ?? 0) + 1;
    $graceAlivePastEnds += ($m->ends_at !== null && $m->ends_at->isPast()) ? 1 : 0;
}

echo '- rows all-time: '.$club->count().' (by tier '.json_encode($byTier).', by source '.json_encode($bySource).')'.PHP_EOL;
echo '- active now: '.$active.' (by tier '.json_encode($activeByTier).')'.PHP_EOL;
echo '- active by days-to-ends bucket: '.json_encode($activeBuckets).PHP_EOL;
echo '- renewal-cancelled: '.$cancelled.' / revoked: '.$revoked.' / grace-alive past ends_at: '.$graceAlivePastEnds.PHP_EOL;

echo '- paid periods (tier != free), row level:'.PHP_EOL;
foreach ($club->where('tier_code', '!=', 'free') as $m) {
    echo '  - id '.$m->id.' · '.$m->tier_code?->value.' · '.$m->term_months.'m · '
        .$m->starts_at?->toDateTimeString().' → '.$m->ends_at?->toDateTimeString()
        .' · grace_until '.$m->grace_until?->toDateTimeString()
        .' · days_left '.(int) $now->copy()->startOfDay()->diffInDays($m->ends_at->copy()->startOfDay(), false)
        .' · source '.$m->source.' · cancelled '.($m->renewal_cancelled_at !== null ? 'yes' : 'no').PHP_EOL;
}

// ---------------------------------------------------------------- surface B
echo PHP_EOL.'## Surface B — course access windows (course_access_windows, enabled scope)'.PHP_EOL;

$scope = array_map(intval(...), (array) config('access_window.enabled_course_ids', []));
$windows = CourseAccessWindow::query()
    ->whereIn('course_id', $scope)
    ->get(['id', 'course_id', 'ends_at']);

$byCourse = [];
$forever = 0;
$liveWindows = 0;
$liveByCourse = [];
$windowBuckets = [];

foreach ($windows as $w) {
    $byCourse[(string) $w->course_id] = ($byCourse[(string) $w->course_id] ?? 0) + 1;
    if ($w->ends_at === null) {
        $forever++;

        continue;
    }
    if (! $w->ends_at->isFuture()) {
        continue;
    }
    $liveWindows++;
    $liveByCourse[(string) $w->course_id] = ($liveByCourse[(string) $w->course_id] ?? 0) + 1;
    $windowBuckets[h8806_bucket($w->ends_at, $now)] = ($windowBuckets[h8806_bucket($w->ends_at, $now)] ?? 0) + 1;
}

echo '- rows in scope '.json_encode($scope).': '.$windows->count().' (by course '.json_encode($byCourse).')'.PHP_EOL;
echo '- forever (ends_at NULL, never reminded): '.$forever.' / live windows: '.$liveWindows.' ('.json_encode($liveByCourse).')'.PHP_EOL;
echo '- live by days-to-ends bucket: '.json_encode($windowBuckets).PHP_EOL;

// ---------------------------------------------------------------- journal
echo PHP_EOL.'## Reminder journal (membership_renewal_reminders)'.PHP_EOL;

$journal = MembershipRenewalReminder::query()->get(['surface', 'stage', 'sent_at']);
$journalByKey = [];
foreach ($journal as $row) {
    $key = $row->surface.'/'.$row->stage;
    $journalByKey[$key] = ($journalByKey[$key] ?? 0) + 1;
}
echo '- rows: '.$journal->count().' (by surface/stage '.json_encode($journalByKey).')'.PHP_EOL;
echo '- sent range: '.($journal->min('sent_at') ?? '—').' .. '.($journal->max('sent_at') ?? '—').PHP_EOL;

// ---------------------------------------------------------------- club payments
echo PHP_EOL.'## Payments on the membership course'.PHP_EOL;

$clubCourse = Course::query()
    ->where('slug', (string) config('membership.club.course_slug', 'club'))
    ->first(['id', 'slug', 'title']);

if ($clubCourse === null) {
    echo '- club course missing — the whole club contour is a no-op'.PHP_EOL;
} else {
    $payments = Payment::query()
        ->where('course_id', $clubCourse->id)
        ->get(['id', 'tariff', 'status', 'amount', 'first_paid_at', 'created_at', 'received_account', 'provider']);

    echo '- course: '.$clubCourse->id.' '.$clubCourse->slug.' «'.$clubCourse->title.'»'.PHP_EOL;
    echo '- payments all-time: '.$payments->count().PHP_EOL;
    foreach ($payments as $p) {
        $note = '';
        $period = ClubMembership::query()->where('payment_id', $p->id)->first(['starts_at', 'ends_at']);
        if ($period !== null && $p->first_paid_at !== null && $period->starts_at !== null) {
            // Early payment = paid before the previous term ended; a first
            // purchase has no previous term, so it reads 0 by construction.
            $note = ' · early_days '.max(0, (int) $period->starts_at->copy()->startOfDay()->diffInDays($p->first_paid_at->copy()->startOfDay(), false));
        }
        echo '  - id '.$p->id.' · '.$p->tariff.' · '.$p->status.' · '.(int) $p->amount.' ₽ · paid_at '.$p->first_paid_at?->toDateTimeString()
            .' · account '.($p->received_account ?? '—').' · provider '.($p->provider ?? '—').$note.PHP_EOL;
    }

    echo '- purchasable tariffs (is_active) — the only legal upgrade grid:'.PHP_EOL;
    $tariffs = DB::table('tariffs')
        ->where('course_id', $clubCourse->id)
        ->where('is_active', 1)
        ->orderBy('membership_tier')
        ->orderBy('membership_months')
        ->get(['id', 'title', 'price', 'membership_tier', 'membership_months']);

    foreach ($tariffs as $t) {
        echo '  - '.$t->membership_tier.' / '.$t->membership_months.'m · '.(int) $t->price.' ₽ · «'.$t->title.'» (tariff '.$t->id.')'.PHP_EOL;
    }
}

// ---------------------------------------------------------------- matrix
echo PHP_EOL.'## Tier access matrix on live cohorts (positive + negative controls)'.PHP_EOL;

$entitlement = app(ClubEntitlement::class);

$paidUserIds = ClubMembership::query()->active()->where('tier_code', '!=', 'free')->pluck('user_id')->unique()->values()->all();
$freeUserIds = ClubMembership::query()->active()->where('tier_code', 'free')->pluck('user_id')->unique()->values()->all();

echo '- paid cohort: '.count($paidUserIds).' users / free-grant cohort: '.count($freeUserIds).' users'.PHP_EOL;
echo '| capability | min tier | paid allowed | free allowed |'.PHP_EOL;
echo '|---|---|---|---|'.PHP_EOL;

foreach (array_keys((array) config('membership.capabilities')) as $capability) {
    $paid = 0;
    $free = 0;
    foreach ($paidUserIds as $userId) {
        $user = User::find($userId);
        $paid += ($user !== null && $entitlement->allows($user, $capability)) ? 1 : 0;
    }
    foreach ($freeUserIds as $userId) {
        $user = User::find($userId);
        $free += ($user !== null && $entitlement->allows($user, $capability)) ? 1 : 0;
    }
    echo '| '.$capability.' | '.(string) config("membership.capabilities.{$capability}").' | '.$paid.'/'.count($paidUserIds).' | '.$free.'/'.count($freeUserIds).' |'.PHP_EOL;
}

// ---------------------------------------------------------------- dry run
echo PHP_EOL.'## Reminder dry-run (no --send: nothing leaves the box)'.PHP_EOL;
Artisan::call('membership:renewal-reminders');
echo '```'.PHP_EOL.Artisan::output().'```'.PHP_EOL;
