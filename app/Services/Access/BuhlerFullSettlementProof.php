<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\User;
use App\Support\BuhlerLessonPages;
use App\Support\Kopecks;
use App\Support\Roles;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** A negative-by-default proof reader, never an entitlement or a financial writer. */
final class BuhlerFullSettlementProof
{
    public function confirms(int $userId, int $courseId, int $groupId, string $editionKey, ?string $packageVersion = null): bool
    {
        // These arguments must come from the verified cohort reader and the
        // server's current commercial agreement mapping, never a request field.
        if (min($userId, $courseId, $groupId) < 1 || $editionKey !== 'buhler-ru-1923'
            || $packageVersion === null || $packageVersion === $editionKey
            || ! preg_match('/\A[a-z0-9][a-z0-9._-]{0,47}\z/D', $packageVersion)) {
            return false;
        }
        try {
            return DB::transaction(function () use ($userId, $courseId, $groupId, $editionKey, $packageVersion): bool {
                if (! Group::query()->whereKey($groupId)->where('status', Group::STATUS_ACTIVE)->exists()
                    || ! Course::query()->whereKey($courseId)->where('slug', BuhlerLessonPages::COURSE_SLUG)->where('is_active', true)->exists()
                    || ! DB::table('course_group')->where('group_id', $groupId)->where('course_id', $courseId)->exists()
                    || ! DB::table('group_user')->where('group_id', $groupId)->where('user_id', $userId)->whereNull('left_at')->exists()) {
                    return false;
                }

                $now = now();
                $r = DB::table('buhler_full_settlements')
                    ->where(['user_id' => $userId, 'course_id' => $courseId, 'group_id' => $groupId,
                        'edition_key' => $editionKey, 'package_version' => $packageVersion])
                    ->where('verified_at', '<=', $now)->where('valid_until', '>', $now)->whereNull('revoked_at')->first();
                // Pilot receipts are short-lived until a trusted revocation feed exists.
                if (! $r || (new \DateTimeImmutable($r->valid_until)) > (new \DateTimeImmutable($r->verified_at))->modify('+24 hours')
                    || $r->edition_key !== $editionKey || $r->package_version !== $packageVersion || $r->currency !== 'RUB'
                    || (int) $r->due_kopecks <= 0 || (int) $r->verified_by === $userId
                    || (int) $r->expected_payments < 1 || (int) $r->expected_payments > 128
                    || ! $this->digest($r->agreement_sha256) || ! $this->digest($r->reconciliation_sha256)
                    || ! User::query()->whereKey($r->verified_by)->whereIn('role', [Roles::ACCOUNTANT, Roles::SUPER_ADMIN])->exists()) {
                    return false;
                }

                $rows = DB::table('buhler_full_settlement_payments')->where('settlement_id', $r->id)->limit(129)->get();
                if ($rows->count() !== (int) $r->expected_payments) {
                    return false;
                }
                $ids = $rows->pluck('payment_id');
                // RefundAccessPolicy's general exclusion is feature-flagged.
                // This exceptional full-book permission refuses any refund row
                // for a source, including unreconciled/pending. Do not infer its net.
                // Unallocated negative money or dual-ledger lineage also requires
                // a different verifier: this v1 supports unambiguous legacy only.
                if (DB::table('payments')->whereIn('refund_of_payment_id', $ids)->exists()
                    || DB::table('payments')->where('user_id', $userId)->where('course_id', $courseId)
                        ->where('amount', '<', 0)->whereNull('refund_of_payment_id')->exists()
                    || DB::table('money_movements')->whereIn('legacy_payment_id', $ids)->exists()) {
                    return false;
                }
                $pays = Payment::query()->paid()->real()->withoutExpiredAccessWindow()->whereIn('id', $ids)
                    ->where('user_id', $userId)->where('course_id', $courseId)->where('group_id', $groupId)
                    ->where('amount', '>', 0)->whereNull('refund_of_payment_id')
                    ->whereNotNull('first_paid_at')->where('first_paid_at', '<=', $r->verified_at)
                    ->whereNotNull('updated_at')->where('updated_at', '<=', $r->verified_at)
                    ->get()->keyBy('id');
                if ($pays->count() !== $rows->count()) {
                    return false;
                }
                $total = 0;
                foreach ($rows as $row) {
                    $p = $pays->get($row->payment_id);
                    $tx = $p?->transaction_id;
                    if (! $p || ! is_string($tx) || trim($tx) === '' || trim($tx) !== $tx
                        || ! preg_match('/\A(?:full|block_[1-9][0-9]*(?:_h[12])?)\z/D', (string) $p->tariff)
                        || ! $this->digest($row->cash_evidence_sha256)
                        || ! hash_equals($row->transaction_sha256, hash('sha256', $tx))
                        || preg_match('/\A(?:access_grant_|promise_grant_|manual(?:[_:-]|$)|virtual(?:[_:-]|$))/i', $tx)
                        || ! in_array($p->provider, [null, 'tochka'], true)
                        || ! in_array($p->received_account, [null, Payment::RECEIVED_SCHOOL], true)
                        || $p->foreign_currency !== null || (float) $p->foreign_amount !== 0.0
                        || $p->access_while_pending || $p->linked_promise_id !== null
                        || (float) $p->prana_spent !== 0.0 || (float) $p->referral_credit_applied !== 0.0
                        || (float) $p->deposit_credit_applied !== 0.0
                        || DB::table('payments')->where('transaction_id', $tx)->count() !== 1) {
                        return false;
                    }
                    $amount = Kopecks::fromDecimal((string) $p->getRawOriginal('amount'));
                    if ($amount <= 0 || $amount !== (int) $row->amount_kopecks || $amount > (int) $r->due_kopecks - $total) {
                        return false;
                    }
                    $total += $amount;
                }

                return $total === (int) $r->due_kopecks;
            });
        } catch (QueryException|\InvalidArgumentException $e) {
            // Absent proof or legacy/ledger schema cannot prove settlement.
            return false;
        }
    }

    private function digest(mixed $s): bool
    {
        return is_string($s) && preg_match('/\A[0-9a-f]{64}\z/D', $s) === 1 && $s !== str_repeat('0', 64);
    }
}
