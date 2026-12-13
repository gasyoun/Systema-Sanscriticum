<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;
use Illuminate\Support\Facades\File;

/**
 * H8849 — lesson-first конкорданс и гиды Бюлера (/dvaram/buhler).
 *
 * Денежный контур: capability lesson_first_concordance (минимум Club, D7/D8)
 * — клубная учётка видит материалы всех 48 уроков; free/basic — тизер с CTA
 * на /klub, гость — тоже тизер (НЕ 403-простыня); top наследует клубный
 * минимум по рангу тиров. Capability НЕ создаёт доступа к чужим курсам:
 * ни грантов, ни виртуальных ключей — это право на письменные материалы,
 * а не на каталог.
 */
final class LessonFirstSurfaceTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
    }

    public function test_guest_is_redirected_to_login_not_403(): void
    {
        // Группа кабинета стоит за middleware auth — гость уходит на login
        // до контроллера (house-поведение всех dvaram-поверхностей).
        $this->get('/dvaram/buhler')->assertRedirect(route('login'));
    }

    public function test_free_user_sees_teaser(): void
    {
        $free = User::factory()->create();

        $this->actingAs($free)->get('/dvaram/buhler')
            ->assertOk()
            ->assertViewHas('canView', false)
            ->assertSee(route('membership.landing'), false)
            ->assertDontSee('Урок XLVIII');
    }

    public function test_basic_user_sees_teaser(): void
    {
        $basic = User::factory()->create();
        $this->payClub($basic, 1, MembershipTier::Basic);

        $this->actingAs($basic)->get('/dvaram/buhler')
            ->assertOk()
            ->assertViewHas('canView', false)
            ->assertDontSee('Урок XLVIII');
    }

    public function test_club_user_sees_all_48_lessons(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $this->actingAs($club)->get('/dvaram/buhler')
            ->assertOk()
            ->assertViewHas('canView', true)
            ->assertViewHas('lessons', fn ($lessons): bool => count($lessons) === 48)
            ->assertSee('Урок XLVIII');
    }

    public function test_top_user_sees_all_lessons_by_rank(): void
    {
        $top = User::factory()->create();
        $this->payClub($top, 1, MembershipTier::Top);

        $this->actingAs($top)->get('/dvaram/buhler')
            ->assertOk()
            ->assertViewHas('canView', true)
            ->assertViewHas('lessons', fn ($lessons): bool => count($lessons) === 48);
    }

    public function test_hidden_membership_surfaces_return_404(): void
    {
        config()->set('features.membership_three_tier_offer', false);
        config()->set('features.membership_three_tier_surfaces', false);

        $free = User::factory()->create();
        $this->actingAs($free)->get('/dvaram/buhler')->assertNotFound();
    }

    public function test_capability_does_not_grant_access_to_other_courses(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $plain = Course::factory()->create(['club_included' => false]);

        $this->actingAs($club)->get('/dvaram/buhler')->assertOk();

        $entitlement = app(ClubEntitlement::class);
        $this->assertFalse($entitlement->coversCourse($club, $plain));
        $this->assertFalse($entitlement->coversCourse($club, $this->clubCourse));
        $this->assertSame([], $entitlement->extraTariffKeys($club, $plain));
        $this->assertDatabaseCount('lesson_access_grants', 0);
    }

    public function test_guide_renders_and_missing_guides_are_honest(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        $fixture = sys_get_temp_dir().'/lesson_first_guides_fixture_h8849.json';
        File::put($fixture, (string) json_encode([
            'version' => 1,
            'items' => [
                'I' => [
                    'title' => 'Гид: урок I — висарга-sandhi',
                    'markdown' => 'Разбор **с исключениями**: сверьтесь с локусом Бюлера.',
                ],
            ],
        ], JSON_UNESCAPED_UNICODE));

        config()->set('membership.lesson_first.guides_path', $fixture);

        try {
            $this->actingAs($club)->get('/dvaram/buhler')
                ->assertOk()
                ->assertSee('Гид: урок I — висарга-sandhi')
                ->assertSee('Разбор <strong', false)
                ->assertSee('гид-разбор готовится', false)
                ->assertViewHas('guideCount', fn ($count): bool => $count === 1);
        } finally {
            @unlink($fixture);
        }
    }

    public function test_empty_guides_file_keeps_page_honest(): void
    {
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);

        config()->set('membership.lesson_first.guides_path', resource_path('data/lesson_first_guides.json'));

        $this->actingAs($club)->get('/dvaram/buhler')
            ->assertOk()
            ->assertViewHas('guideCount', fn ($count): bool => $count === 0)
            ->assertSee('гид-разбор готовится', false);
    }
}
