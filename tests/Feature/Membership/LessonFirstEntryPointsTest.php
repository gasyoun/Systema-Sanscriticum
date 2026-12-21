<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\User;

/**
 * 21-12-2026 (MG go, «сервис-остров»): /dvaram/lesson-first не имел ни одной
 * ссылки в продукте — 0 органических заходов за 5 дней (nginx, LESSON_FIRST_METRICS.md)
 * при живом клубном праве lesson_first_concordance. Входы:
 * 1) пункт «Разборы Бюлера» в nav-club-tools (по образцу Конкорданса/Методичек/Коши);
 * 2) линк «поурочные разборы Бюлера →» со страницы Конкорданса (гейт по тому же
 *    резолверу ClubEntitlement, иначе ссылка ведёт в 403).
 */
final class LessonFirstEntryPointsTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
    }

    public function test_nav_shows_entry_for_club_and_hides_without_right(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $this->actingAs($club)->get('/dvaram/lesson-first')
            ->assertOk()
            ->assertSee('Разборы Бюлера');

        // Уровень без права (free) — нав-пункт скрыт, поверхность продаёт тизер.
        $free = User::factory()->create();
        $this->actingAs($free)->get('/dvaram/lesson-first')
            ->assertOk()
            ->assertSee('Подключить клуб')
            ->assertDontSee('Разборы Бюлера');
    }

    public function test_methodichka_show_links_lesson_first_only_for_buhler_book(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        // Бюлер-методичка → мостик в поурочные разборы + Конкорданс.
        $this->actingAs($club)->get('/dvaram/metodichki/buhler-metodichka-buhler-companion-2026')
            ->assertOk()
            ->assertSee('поурочные разборы Бюлера')
            ->assertSee('Конкорданс грамматик');

        // Кочергина-методичка → поурочных разборов Бюлера нет (они про Бюлера), Конкорданс есть.
        $this->actingAs($club)->get('/dvaram/metodichki/kochergina-metodichka-kochergina-companion-2026')
            ->assertOk()
            ->assertDontSee('поурочные разборы Бюлера')
            ->assertSee('Конкорданс грамматик');
    }

    public function test_concordance_page_links_lesson_first_for_entitled_only(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $this->actingAs($club)->get('/dvaram/concordance')
            ->assertOk()
            ->assertSee('поурочные разборы Бюлера');

        // Гейт по резолверу: без права линка нет — не ведём в 403.
        config()->set('membership.capabilities.lesson_first_concordance', null);

        $this->actingAs($club)->get('/dvaram/concordance')
            ->assertOk()
            ->assertDontSee('поурочные разборы Бюлера');
    }
}
