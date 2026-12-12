<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Tariff;

/**
 * H8802 — команда `membership:align-offer-tariffs`.
 *
 * Проверяется ровно то, из-за чего она написана: витрина обещает цены сетки
 * H8790, а строка тарифа хранит старую лестницу, и `guardCheckout()` отвечает
 * 409 на живую кнопку. Команда обязана (а) увидеть расхождение, (б) ничего не
 * менять без `--apply`, (в) записать только ЦЕНУ, (г) быть идемпотентной,
 * (д) не заводить строку для тира, чья продажа закрыта флагом.
 */
final class AlignOfferTariffsTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_three_tier_sales', true);
    }

    /** Строка тарифа «как на проде 09-12-2026»: цена старой лестницы (5/15 %). */
    private function legacyRow(int $months, MembershipTier $tier = MembershipTier::Club): Tariff
    {
        $legacy = match ($months) {
            3 => $tier === MembershipTier::Club ? 5700.0 : 14250.0,
            12 => $tier === MembershipTier::Club ? 20400.0 : 51000.0,
            default => (float) $tier->monthlyPrice(),
        };

        return Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'title' => $tier->value.' — '.$months.' мес',
            'type' => 'full',
            'price' => $legacy,
            'membership_months' => $months,
            'membership_tier' => $tier,
            'is_active' => true,
        ]);
    }

    public function test_dry_run_sees_the_drift_and_changes_nothing(): void
    {
        $quarter = $this->legacyRow(3);
        $year = $this->legacyRow(12);
        $this->legacyRow(1)->update(['price' => 2000.0]);

        $this->artisan('membership:align-offer-tariffs')
            ->expectsOutputToContain('Сухой прогон: расхождений 2')
            ->assertExitCode(0);

        $this->assertSame(5700.0, (float) $quarter->fresh()->price);
        $this->assertSame(20400.0, (float) $year->fresh()->price);
    }

    public function test_apply_writes_only_the_approved_price(): void
    {
        $quarter = $this->legacyRow(3);
        $quarter->update(['title' => 'Шикша — квартал (ручная подпись)']);

        $this->artisan('membership:align-offer-tariffs', ['--apply' => true])
            ->assertExitCode(0);

        $fresh = $quarter->fresh();
        $this->assertSame(6000.0, (float) $fresh->price);
        // Команда меняет ЦЕНУ и только её: подпись, срок, тир и активность — как были.
        $this->assertSame('Шикша — квартал (ручная подпись)', $fresh->title);
        $this->assertSame(3, (int) $fresh->membership_months);
        $this->assertSame(MembershipTier::Club, $fresh->membership_tier);
        $this->assertTrue((bool) $fresh->is_active);
    }

    public function test_apply_is_idempotent(): void
    {
        $this->legacyRow(3);
        $this->legacyRow(12);

        $this->artisan('membership:align-offer-tariffs', ['--apply' => true])->assertExitCode(0);

        // Второй прогон: расхождений нет, писать нечего.
        $this->artisan('membership:align-offer-tariffs')
            ->expectsOutputToContain('Сетка совпадает')
            ->assertExitCode(0);
    }

    public function test_check_exits_non_zero_while_drift_remains(): void
    {
        $this->legacyRow(3);

        $this->artisan('membership:align-offer-tariffs', ['--check' => true])
            ->assertExitCode(1);

        $this->artisan('membership:align-offer-tariffs', ['--apply' => true])->assertExitCode(0);

        $this->artisan('membership:align-offer-tariffs', ['--check' => true])
            ->assertExitCode(0);
    }

    public function test_refuses_to_work_when_the_offer_is_off(): void
    {
        config()->set('features.membership_three_tier_offer', false);
        $quarter = $this->legacyRow(3);

        $this->artisan('membership:align-offer-tariffs', ['--apply' => true])
            ->expectsOutputToContain('ВЫКЛЮЧЕН')
            ->assertExitCode(1);

        $this->assertSame(5700.0, (float) $quarter->fresh()->price);
    }

    public function test_reports_a_missing_tier_row_without_creating_it(): void
    {
        // Арий (top) на проде не продаётся: тарифов нет вовсе, MEMBERSHIP_TOP=OFF.
        $this->artisan('membership:align-offer-tariffs', ['--apply' => true])
            ->expectsOutputToContain('НЕТ СТРОКИ')
            ->assertExitCode(0);

        $this->assertSame(0, Tariff::query()->where('membership_tier', MembershipTier::Top)->count(),
            'Команда не имеет права заводить продажу тира, закрытого флагом');
    }

    public function test_duplicate_rows_for_one_term_stop_the_run(): void
    {
        $this->legacyRow(3);
        $this->legacyRow(3);

        $this->artisan('membership:align-offer-tariffs', ['--apply' => true])
            ->expectsOutputToContain('несколько строк')
            ->assertExitCode(1);
    }

    /**
     * H8802, вторая половина: `membership:rehearse` сверяет строки тем же
     * `hasExpectedMembershipPrice()` / `expectedMembershipPrice()`. Именно
     * поэтому репетиция на проде 09-12-2026 честно кричала FAIL по 3/12 мес:
     * ожидание берётся из сетки предложения, а не из старой лестницы.
     * Если этот тест покраснеет — репетиция начнёт одобрять неверные цены.
     */
    public function test_tariff_expectation_follows_the_offer_grid(): void
    {
        $quarter = $this->legacyRow(3);

        $this->assertSame(6000, $quarter->expectedMembershipPrice());
        $this->assertFalse($quarter->hasExpectedMembershipPrice());

        $quarter->update(['price' => 6000.0]);

        $this->assertTrue($quarter->fresh()->hasExpectedMembershipPrice());
    }

    public function test_tariff_expectation_falls_back_to_the_ladder_when_offer_is_off(): void
    {
        config()->set('features.membership_three_tier_offer', false);

        $quarter = $this->legacyRow(3);

        // Вне контура предложения действует сетка лестницы: 2 000 × 3 − 5 %.
        $this->assertSame(5700, $quarter->expectedMembershipPrice());
        $this->assertTrue($quarter->hasExpectedMembershipPrice());
    }
}
