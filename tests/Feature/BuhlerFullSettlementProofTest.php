<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Group;
use App\Models\User;
use App\Services\Access\BuhlerFullSettlementProof;
use App\Support\BuhlerLessonPages;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BuhlerFullSettlementProofTest extends TestCase
{
    use RefreshDatabase;

    private const ED = 'buhler-ru-1923';

    private const PACKAGE = 'fixture-entire-v3';

    private function fixture(): array
    {
        $u = User::factory()->create();
        $actor = User::factory()->create(['role' => Roles::ACCOUNTANT]);
        $c = Course::factory()->create(['slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true]);
        $g = Group::factory()->create(['status' => Group::STATUS_ACTIVE]);
        $g->courses()->attach($c);
        $u->groups()->attach($g);
        $r = DB::table('buhler_full_settlements')->insertGetId(['user_id' => $u->id, 'course_id' => $c->id, 'group_id' => $g->id,
            'edition_key' => self::ED, 'package_version' => self::PACKAGE, 'due_kopecks' => 40000, 'currency' => 'RUB',
            'agreement_sha256' => hash('sha256', 'fake-full-contract'), 'reconciliation_sha256' => hash('sha256', 'fake-cash-net'),
            'expected_payments' => 2, 'verified_by' => $actor->id, 'verified_at' => now(), 'valid_until' => now()->addHour()]);
        $payments = [];
        foreach ([150, 250] as $i => $amt) {
            $tx = 'bank-fixture-'.$i;
            $p = DB::table('payments')->insertGetId(['user_id' => $u->id, 'course_id' => $c->id, 'group_id' => $g->id, 'tariff' => 'block_'.($i + 1), 'amount' => $amt,
                'status' => 'paid', 'first_paid_at' => now()->subDay(), 'created_at' => now()->subDays(2), 'updated_at' => now()->subDay(), 'is_conditional' => false, 'transaction_id' => $tx]);
            DB::table('buhler_full_settlement_payments')->insert(['settlement_id' => $r, 'payment_id' => $p, 'amount_kopecks' => $amt * 100,
                'transaction_sha256' => hash('sha256', $tx), 'cash_evidence_sha256' => hash('sha256', 'fake-receipt-'.$i)]);
            $payments[] = $p;
        }

        return [$u->id, $c->id, $g->id, $r, ...$payments];
    }

    public function test_requires_complete_attested_obligation_and_current_package_not_edition_label(): void
    {
        [$u,$c,$g,$r,$p,$q] = $this->fixture();
        $s = app(BuhlerFullSettlementProof::class);
        $this->assertTrue($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
        $this->assertFalse($s->confirms($u, $c, $g, self::ED));
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::ED));
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, 'old-package'));
        Group::query()->whereKey($g)->update(['status' => Group::STATUS_ARCHIVED]);
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
        Group::query()->whereKey($g)->update(['status' => Group::STATUS_ACTIVE]);
        $this->assertFalse($s->confirms($u, $c, $g + 999, self::ED, self::PACKAGE));
        $this->assertFalse($s->confirms($u + 999, $c, $g, self::ED, self::PACKAGE));
        DB::table('buhler_full_settlements')->where('id', $r)->update(['due_kopecks' => 40001]);
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
        DB::table('buhler_full_settlements')->where('id', $r)->update(['due_kopecks' => 40000]);
        DB::table('buhler_full_settlement_payments')->where('payment_id', $q)->delete();
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
    }

    public function test_refund_even_partial_blocks_regardless_of_global_policy_flag(): void
    {
        [$u,$c,$g,$r,$p] = $this->fixture();
        config()->set('features.money_refund_access_rules', false);
        $s = app(BuhlerFullSettlementProof::class);
        $this->assertTrue($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
        DB::table('payments')->insert(['user_id' => $u, 'course_id' => $c, 'group_id' => $g, 'tariff' => 'Расход', 'amount' => -1, 'status' => 'paid',
            'refund_of_payment_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
    }

    public function test_actor_currency_membership_and_partial_evidence_fail_closed(): void
    {
        [$u,$c,$g,$r,$p] = $this->fixture();
        $s = app(BuhlerFullSettlementProof::class);
        foreach ([['currency', 'USD'], ['valid_until', now()->addDays(2)], ['valid_until', now()->subHour()], ['verified_by', $u], ['agreement_sha256', str_repeat('0', 64)], ['expected_payments', 1]] as [$col,$bad]) {
            $a = DB::table('buhler_full_settlements')->where('id', $r);
            $old = $a->value($col);
            $a->update([$col => $bad]);
            $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE), $col);
            $a->update([$col => $old]);
        }
        $this->assertTrue($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
        DB::table('group_user')->where('group_id', $g)->where('user_id', $u)->update(['left_at' => now()]);
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
    }

    public function test_fake_transaction_not_cash_even_if_a_receipt_wrongly_links_to_it(): void
    {
        [$u,$c,$g,$r,$p] = $this->fixture();
        $s = app(BuhlerFullSettlementProof::class);
        foreach (['promise_grant_#24', 'access_grant_#345', 'manual-partial', 'virtual-full'] as $tx) {
            DB::table('payments')->where('id', $p)->update(['transaction_id' => $tx]);
            DB::table('buhler_full_settlement_payments')->where('payment_id', $p)->update(['transaction_sha256' => hash('sha256', $tx)]);
            $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
        }
    }

    public function test_bad_payment_class_status_group_or_receipt_cannot_grant(): void
    {
        [$u,$c,$g,$r,$p] = $this->fixture();
        $s = app(BuhlerFullSettlementProof::class);
        $otherGroup = Group::factory()->create();
        $changes = [['tariff', 'b2b_group'], ['group_id', $otherGroup->id], ['is_conditional', true], ['foreign_currency', 'USD'], ['foreign_amount', 1], ['provider', 'paypal'], ['received_account', 'teacher_personal'], ['status', 'pending'], ['amount', 149], ['access_while_pending', true], ['prana_spent', 1],
            ['transaction_id', 'access_grant_#1'], ['transaction_id', ''], ['updated_at', now()->addMinute()]];
        foreach ($changes as [$col,$bad]) {
            $query = DB::table('payments')->where('id', $p);
            $old = $query->value($col);
            $query->update([$col => $bad]);
            $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE), $col);
            $query->update([$col => $old]);
        }
        $this->assertTrue($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
        DB::table('buhler_full_settlements')->where('id', $r)->update(['revoked_at' => now()]);
        $this->assertFalse($s->confirms($u, $c, $g, self::ED, self::PACKAGE));
    }
}
