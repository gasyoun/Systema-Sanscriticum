<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;
use App\Support\Roles;

/**
 * Запуск лестницы v2 в день даты (ADR-0018): витрина публична, гейт не режет
 * персонал и владельцев купленных записей, вместо 403 — страница апгрейда,
 * титулы в БД переименовываются, баннер виден только тем, кто реально теряет.
 */
final class LadderV2LaunchTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.cabinet_hybrid', true);
        config()->set('features.membership_advanced_features', false);
        config()->set('membership.ladder_v2.override', true);
    }

    public function test_klub_landing_is_public_after_launch(): void
    {
        $this->get(route('membership.landing'))
            ->assertOk()
            ->assertSee('Оптимальный')
            ->assertSee('Всё из тарифа «Оптимальный»')
            ->assertSee('Всё из тарифа «Максимальный»')
            ->assertDontSee('Превью для супер-админа')
            ->assertDontSee('Всё из «Базового»')
            ->assertDontSee('Всё из «Клуба»')
            ->assertDontSee('Свободный');
    }

    public function test_staff_pass_the_gate_but_never_get_club_recordings(): void
    {
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $entitlement = app(ClubEntitlement::class);

        $this->assertTrue($entitlement->allows($manager, 'library'));
        $this->assertTrue($entitlement->allows($manager, 'standard_exercises'));
        // 'recordings' — право на содержимое клуба, а не инструмент персонала.
        $this->assertFalse($entitlement->allows($manager, 'recordings'));
    }

    public function test_course_owner_keeps_the_owned_shelf_but_a_free_user_does_not(): void
    {
        $owner = User::factory()->create();
        $this->enrollInOrdinaryCourse($owner);
        $free = User::factory()->create();

        $entitlement = app(ClubEntitlement::class);

        $this->assertTrue($entitlement->allows($owner, 'library'));
        $this->assertFalse($entitlement->allows($free, 'library'));
    }

    public function test_gated_library_redirects_to_the_upgrade_page_instead_of_403(): void
    {
        $free = User::factory()->create();

        $this->actingAs($free)
            ->get(route('student.library'))
            ->assertRedirect(route('membership.upgrade', ['from' => 'library']));

        $this->actingAs($free)
            ->get(route('membership.upgrade', ['from' => 'library']))
            ->assertOk()
            ->assertSee('Купленные курсы и записи остаются');
    }

    public function test_club_course_page_does_not_sell_membership_tariffs(): void
    {
        $this->clubCourse->forceFill(['is_visible' => true])->save();
        $this->clubTariff(1, MembershipTier::Club);
        Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'title' => 'Обычный тариф курса',
            'membership_tier' => null,
        ]);

        $this->get(route('shop.course.show', $this->clubCourse))
            ->assertOk()
            ->assertSee('Обычный тариф курса')
            ->assertDontSee('club — 1 мес');
    }

    public function test_rename_command_is_dry_by_default_and_does_not_cascade(): void
    {
        $basic = Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'title' => 'Базовый — 1 месяц',
            'membership_tier' => MembershipTier::Basic->value,
        ]);
        $club = Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'title' => 'Клуб — 1 месяц',
            'membership_tier' => MembershipTier::Club->value,
        ]);
        $top = Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'title' => 'Максимальный — 1 месяц',
            'membership_tier' => MembershipTier::Top->value,
        ]);

        $this->artisan('membership:rename-ladder-v2-tariff-titles')->assertSuccessful();
        $this->assertSame('Базовый — 1 месяц', $basic->fresh()->title);

        $this->artisan('membership:rename-ladder-v2-tariff-titles', ['--apply' => true])->assertSuccessful();
        $this->assertSame('Оптимальный — 1 месяц', $basic->fresh()->title);
        $this->assertSame('Максимальный — 1 месяц', $club->fresh()->title);
        // Клуб получил имя «Максимальный» — титул top не должен уехать за ним.
        $this->assertSame('Премиум — 1 месяц', $top->fresh()->title);

        $this->artisan('membership:rename-ladder-v2-tariff-titles', ['--apply' => true])->assertSuccessful();
        $this->assertSame('Оптимальный — 1 месяц', $basic->fresh()->title);
        $this->assertSame('Премиум — 1 месяц', $top->fresh()->title);
    }

    public function test_banner_targets_only_users_without_a_tier_and_respects_the_dismiss_cookie(): void
    {
        $free = User::factory()->create();
        $member = User::factory()->create();
        $this->payClub($member, 1, MembershipTier::Basic);

        $this->actingAs($free)
            ->get(route('membership.upgrade'))
            ->assertOk()
            ->assertSee('Купленные курсы и записи остаются');

        $this->actingAs($free)
            ->withCookie('ladder_v2_banner_dismissed', '1')
            ->get(route('membership.upgrade'))
            ->assertOk()
            ->assertDontSee('Купленные курсы и записи остаются');

        $this->actingAs($member)
            ->get(route('membership.upgrade'))
            ->assertOk()
            ->assertDontSee('Купленные курсы и записи остаются');
    }
}
