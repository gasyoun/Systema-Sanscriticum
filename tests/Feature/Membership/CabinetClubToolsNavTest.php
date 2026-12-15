<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;

/**
 * H8804 — инструменты подписки в навигации кабинета.
 *
 * Повод: `/dvaram/concordance`, `/dvaram/metodichki` и `/dvaram/kosha` не имели
 * ни одной ссылки в интерфейсе (grep по ресурсам и app давал только сами
 * страницы). Подписчик платил за «Поиск по Конкордансу грамматик и методички»
 * и не мог найти их из кабинета.
 *
 * Контракт гейта: ссылка есть ⇔ страница откроется. Поэтому проверяем обе
 * стороны — подписчик видит три ссылки, человек без права не видит ни одной
 * (иначе ссылка ведёт в 403), а при выключенном контуре предложения не видит
 * и подписчик (контроллер отвечает 404).
 */
final class CabinetClubToolsNavTest extends MembershipTestCase
{
    private function withOffer(bool $on = true): void
    {
        config()->set('features.membership_three_tier_offer', $on);
        config()->set('features.cabinet_hybrid', true);
        // phpunit.xml отодвигает старт лестницы на 2099, а на проде она активна
        // с 01-12-2026 — именно она включает club-возможности при выключенном
        // membership_advanced_features, поэтому здесь её и включаем.
        config()->set('membership.ladder_v2.override', true);
    }

    public function test_club_member_sees_the_three_tool_links_in_the_cabinet(): void
    {
        $this->withOffer();
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('>Подписка</div>', false)
            ->assertSee(route('student.concordance'), false)
            ->assertSee(route('student.metodichki'), false)
            ->assertSee(route('student.kosha'), false)
            ->assertSee('Конкорданс грамматик', false)
            ->assertSee('Методички', false)
            ->assertSee('Коша-словарь', false);
    }

    public function test_people_without_the_right_see_no_links(): void
    {
        $this->withOffer();

        // Ни периода, ни купленного курса: контроллеры ответят 403, значит и
        // ссылок в навигации быть не должно.
        $plain = User::factory()->create();

        $this->actingAs($plain)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee(route('student.concordance'), false)
            ->assertDontSee(route('student.metodichki'), false)
            ->assertDontSee(route('student.kosha'), false);
    }

    public function test_links_disappear_when_the_offer_contour_is_off(): void
    {
        // Контроллеры в этом состоянии отвечают 404 (surfacesVisibleFor), так что
        // ссылка была бы мёртвой даже у подписчика.
        $this->withOffer(false);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertDontSee(route('student.concordance'), false)
            ->assertDontSee(route('student.metodichki'), false)
            ->assertDontSee(route('student.kosha'), false);
    }

    public function test_links_work_in_the_classic_cabinet_layout_too(): void
    {
        $this->withOffer();
        config()->set('features.cabinet_hybrid', false);

        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->actingAs($user)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee(route('student.concordance'), false)
            ->assertSee(route('student.kosha'), false);
    }
}
