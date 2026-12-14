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
        config()->set('membership.buhler_block_gate.user_ids', '5837');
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
        $this->payClub('2026-12-18 12:00:00');

        $this->gate()->guard($this->student, $this->blockTariff(13));
        $this->addToAssertionCount(1);
    }

    public function test_it_refuses_a_club_paid_after_the_deadline(): void
    {
        $this->payClub('2026-12-20 12:00:00');

        $this->expectException(ValidationException::class);

        $this->gate()->guard($this->student, $this->blockTariff(13));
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

    public function test_it_ignores_another_student(): void
    {
        $other = User::factory()->create();

        $this->gate()->guard($other, $this->blockTariff(13));
        $this->addToAssertionCount(1);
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

    private function payClub(string $when): void
    {
        $paidAt = Carbon::parse($when, 'Europe/Moscow');

        $payment = Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->club->id,
            'amount' => 2000,
            'tariff' => 'membership_club_1m',
            'status' => 'paid',
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);

        ClubMembership::create([
            'user_id' => $this->student->id,
            'payment_id' => $payment->id,
            'tier_code' => MembershipTier::Club,
            'term_months' => 1,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'grace_until' => now()->addMonth()->addDays(3),
            'source' => ClubMembership::SOURCE_OFFER_PAYMENT,
        ]);
    }
}
