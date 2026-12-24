<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Checkout\BuhlerBlockClubGate;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class BuhlerBlockClubGateTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $buhler;

    private Course $club;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.buhler_block_club_gate', true);
        config()->set('membership.buhler_block_gate.min_block', 13);
        config()->set('membership.buhler_block_gate.deadline', '2026-12-19 23:59:59');

        $this->student = User::factory()->create();
        $this->student->id = 5837;
        $this->student->save();

        $this->buhler = Course::factory()->create(['slug' => BuhlerLessonPages::COURSE_SLUG]);
        $this->club = Course::factory()->create(['slug' => 'club']);
    }

    public function test_it_refuses_block_13_without_club(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Шикша');

        $this->gate()->guard($this->student, $this->blockTariff(13));
    }

    public function test_it_allows_block_13_after_a_timely_paid_club(): void
    {
        $this->payPlan('2026-12-18 12:00:00');

        $this->gate()->guard($this->student, $this->blockTariff(13));
        $this->addToAssertionCount(1);
    }

    public function test_it_allows_block_13_after_a_timely_top_plan(): void
    {
        $this->payPlan('2026-12-17 09:00:00', 'membership_top_1m', MembershipTier::Top);

        $this->gate()->guard($this->student, $this->blockTariff(13));
        $this->addToAssertionCount(1);
    }

    public function test_it_refuses_a_club_paid_after_the_deadline(): void
    {
        $this->payPlan('2026-12-20 12:00:00');

        $this->expectException(ValidationException::class);

        $this->gate()->guard($this->student, $this->blockTariff(13));
    }

    public function test_it_refuses_block_13_with_an_active_promo_trial(): void
    {
        $this->promoTrial();

        $this->expectException(ValidationException::class);

        $this->gate()->guard($this->student, $this->blockTariff(13));
    }

    public function test_it_allows_block_13_for_a_student_with_a_personal_waiver(): void
    {
        $this->student->forceFill(['buhler_block_club_gate_waiver' => true])->save();

        $this->gate()->guard($this->student, $this->blockTariff(13));
        $this->addToAssertionCount(1);
    }

    public function test_personal_waiver_does_not_apply_to_another_student(): void
    {
        $this->student->forceFill(['buhler_block_club_gate_waiver' => true])->save();
        $other = User::factory()->create();

        $this->expectException(ValidationException::class);

        $this->gate()->guard($other, $this->blockTariff(13));
    }

    public function test_personal_waiver_also_opens_bundle_and_full_course(): void
    {
        $this->student->forceFill(['buhler_block_club_gate_waiver' => true])->save();

        $bundle = new Tariff(['type' => 'bundle', 'start_block' => 10, 'end_block' => 21]);
        $bundle->setRelation('course', $this->buhler);
        $full = new Tariff(['type' => 'full']);
        $full->setRelation('course', $this->buhler);

        $this->assertNull($this->gate()->refusal($this->student, $bundle));
        $this->assertNull($this->gate()->refusal($this->student, $full));
    }

    public function test_it_allows_block_13_for_a_payment_created_late_on_the_deadline_day(): void
    {
        $this->payPlan('2026-12-19 23:00:00');

        $this->gate()->guard($this->student, $this->blockTariff(13));
        $this->addToAssertionCount(1);
    }

    public function test_it_refuses_a_bundle_that_covers_block_13(): void
    {
        $tariff = new Tariff(['type' => 'bundle', 'start_block' => 10, 'end_block' => 21]);
        $tariff->setRelation('course', $this->buhler);

        $this->expectException(ValidationException::class);

        $this->gate()->guard($this->student, $tariff);
    }

    public function test_it_ignores_block_12(): void
    {
        $this->gate()->guard($this->student, $this->blockTariff(12));
        $this->addToAssertionCount(1);
    }

    public function test_it_applies_to_another_student_too(): void
    {
        $other = User::factory()->create();

        $this->expectException(ValidationException::class);

        $this->gate()->guard($other, $this->blockTariff(13));
    }

    public function test_it_ignores_another_course(): void
    {
        $tariff = $this->blockTariff(13);
        $tariff->setRelation('course', Course::factory()->create(['slug' => 'other-course']));

        $this->gate()->guard($this->student, $tariff);
        $this->addToAssertionCount(1);
    }

    public function test_it_ignores_a_gift(): void
    {
        $this->gate()->guard($this->student, $this->blockTariff(13), true);
        $this->addToAssertionCount(1);
    }

    public function test_it_ignores_when_the_flag_is_off(): void
    {
        config()->set('features.buhler_block_club_gate', false);

        $this->gate()->guard($this->student, $this->blockTariff(13));
        $this->addToAssertionCount(1);
    }

    public function test_refusal_names_the_reason_that_guard_throws(): void
    {
        $refusal = $this->gate()->refusal($this->student, $this->blockTariff(13));

        $this->assertIsString($refusal);
        $this->assertStringContainsString('Шикша', $refusal);

        try {
            $this->gate()->guard($this->student, $this->blockTariff(13));
            $this->fail('guard() должен был отказать.');
        } catch (ValidationException $exception) {
            $this->assertSame($refusal, $exception->errors()['tariff_id'][0]);
        }
    }

    public function test_refusal_is_null_while_the_tariff_is_sold(): void
    {
        $this->payPlan('2026-12-18 12:00:00');

        $this->assertNull($this->gate()->refusal($this->student, $this->blockTariff(13)));
        $this->assertNull($this->gate()->refusal(null, $this->blockTariff(13)));
    }

    public function test_refusal_is_null_outside_the_gate_like_guard(): void
    {
        $this->assertNull($this->gate()->refusal($this->student, $this->blockTariff(12)));
        $this->assertNull($this->gate()->refusal($this->student, $this->blockTariff(13), true));

        config()->set('features.buhler_block_club_gate', false);

        $this->assertNull($this->gate()->refusal($this->student, $this->blockTariff(13)));
    }

    private function gate(): BuhlerBlockClubGate
    {
        return app(BuhlerBlockClubGate::class);
    }

    private function blockTariff(int $block): Tariff
    {
        $tariff = new Tariff(['type' => 'block', 'block_number' => $block]);
        $tariff->setRelation('course', $this->buhler);

        return $tariff;
    }

    private function payPlan(
        string $when,
        string $key = 'membership_club_1m',
        MembershipTier $tier = MembershipTier::Club,
    ): void {
        $paidAt = Carbon::parse($when, 'Europe/Moscow');

        $payment = Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->club->id,
            'amount' => 2000,
            'tariff' => $key,
            'status' => 'paid',
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);

        ClubMembership::create([
            'user_id' => $this->student->id,
            'payment_id' => $payment->id,
            'tier_code' => $tier,
            'term_months' => 1,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'grace_until' => now()->addMonth()->addDays(3),
            'source' => ClubMembership::SOURCE_OFFER_PAYMENT,
        ]);
    }

    private function promoTrial(MembershipTier $tier = MembershipTier::Club): void
    {
        ClubMembership::create([
            'user_id' => $this->student->id,
            'payment_id' => null,
            'tier_code' => $tier,
            'term_months' => 1,
            'starts_at' => now()->subDays(8),
            'ends_at' => now()->addDays(7),
            'grace_until' => now()->addDays(7),
            'grace_days' => 0,
            'source' => ClubMembership::SOURCE_PROMO_TRIAL,
        ]);
    }
}
