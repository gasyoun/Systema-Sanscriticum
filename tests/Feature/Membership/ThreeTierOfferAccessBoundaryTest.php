<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\CourseAccessWindow;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;
use App\Services\Membership\ClubMembershipService;
use App\Support\Roles;

/**
 * H8790 — границы утверждённого трёхпланового предложения.
 *
 *  - подписка на архив записей/полку — только Арий (Top); Шикша (Club) и
 *    Чандала (Free) на неё не проходят через реальные ворота записи;
 *  - архивные Standard/Professional остаются правами купленного продукта,
 *    даже когда их ранг совпадает с Club;
 *  - купленная обычная запись играет без членства;
 *  - отмена Шикши/Ария останавливает права на ends_at, не задевая купленное
 *    видео;
 *  - остановка продажи не прячет уже купленные гейтованные поверхности.
 */
final class ThreeTierOfferAccessBoundaryTest extends MembershipTestCase
{
    private const EMBED = 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_three_tier_surfaces', false);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_advanced_features', true);
        config()->set('features.membership_top', true);
        config()->set('features.membership_recording_enforce', true);
        config()->set('features.membership_recording_shadow', false);
        config()->set('features.membership_recording_pilot', false);
        // This suite tests tier boundaries, not the new Арий allowlist. Put its
        // shelf course in the allowlist so Top keeps the access it had here;
        // the allowlist itself is pinned in TopArchiveAllowlistTest.
        config()->set('membership.top_archive.course_slugs', [$this->shelfCourse->slug]);

        $this->shelfLesson->update(['youtube_url' => 'https://youtu.be/dQw4w9WgXcQ']);
    }

    private function gateUrl(Course $course, Lesson $lesson): string
    {
        return route('student.recording.gate', [$course->slug, $lesson->id, 'youtube']);
    }

    private function shelfGroupId(): int
    {
        return (int) $this->shelfCourse->groups()->firstOrFail()->id;
    }

    public function test_recording_gate_denies_free_and_club_but_allows_top_and_archive_tiers(): void
    {
        $free = User::factory()->create();
        $free->groups()->attach($this->shelfGroupId());
        $this->actingAs($free)
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertNotFound();

        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);
        $this->actingAs($club->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertNotFound();

        $top = User::factory()->create();
        $this->payClub($top, 1, MembershipTier::Top);
        $this->actingAs($top->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);

        $standard = User::factory()->create();
        $this->payClub($standard, 12, MembershipTier::Standard);
        $this->actingAs($standard->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);

        $professional = User::factory()->create();
        $this->payClub($professional, 12, MembershipTier::Professional);
        $this->actingAs($professional->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);
    }

    public function test_purchased_ordinary_recording_plays_without_membership_and_unpurchased_is_404(): void
    {
        $buyer = User::factory()->create();
        $buyer->groups()->attach($this->shelfGroupId());
        Payment::create([
            'user_id' => $buyer->id,
            'course_id' => $this->shelfCourse->id,
            'amount' => 6000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        $this->actingAs($buyer)
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);

        $unpurchased = User::factory()->create();
        $unpurchased->groups()->attach($this->shelfGroupId());

        $this->actingAs($unpurchased)
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertNotFound();
    }

    public function test_club_and_standard_together_keep_archive_rights_despite_equal_rank(): void
    {
        $user = User::factory()->create();
        $service = app(ClubMembershipService::class);

        // Реальная одновременность: ручные периоды, оба живые, ранг 20 у обоих.
        $service->grantManualPeriod($user, 1, ClubMembership::SOURCE_MANUAL, MembershipTier::Club);
        $service->grantManualPeriod($user, 12, ClubMembership::SOURCE_MANUAL, MembershipTier::Standard);

        $entitlement = app(ClubEntitlement::class);

        $this->assertTrue(
            $entitlement->allows($user->fresh(), 'recordings'),
            'Standard — отдельно купленный архивный продукт, его право не должно теряться из-за ранга Club'
        );
        $this->assertTrue($entitlement->coversCourse($user->fresh(), $this->shelfCourse->fresh()));

        $this->actingAs($user->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);
    }

    public function test_cancelled_offer_period_stops_at_ends_at_but_keeps_purchased_video(): void
    {
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);

        $ordinaryCourse = Course::factory()->create();
        $ordinaryGroup = Group::create(['name' => 'Обычный купленный курс']);
        $ordinaryCourse->groups()->attach($ordinaryGroup->id);
        $user->groups()->attach($ordinaryGroup->id);
        $ordinaryLesson = Lesson::factory()->create([
            'course_id' => $ordinaryCourse->id,
            'group_id' => $ordinaryGroup->id,
            'block_number' => 1,
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ]);
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $ordinaryCourse->id,
            'amount' => 6000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        // До отмены архив открыт.
        $this->actingAs($user->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);

        $this->actingAs($user->fresh())
            ->post(route('student.membership.cancel'))
            ->assertRedirect();

        $membership = ClubMembership::query()
            ->where('user_id', $user->id)
            ->orderByDesc('ends_at')
            ->firstOrFail();

        // Отмена — не снятие: до ends_at права Шикши/Ария ещё живут.
        $this->travelTo($membership->ends_at->copy()->subMinute());
        $this->actingAs($user->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);

        // После ends_at грейс не продлевает ПОДПИСОЧНЫЕ права.
        $this->travelTo($membership->ends_at->copy()->addSecond());
        app()->forgetInstance(ClubEntitlement::class);

        $this->actingAs($user->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertNotFound();

        // Купленное видео — отдельный товар, оно остаётся.
        $this->actingAs($user->fresh())
            ->get($this->gateUrl($ordinaryCourse, $ordinaryLesson))
            ->assertRedirect(self::EMBED);
    }

    public function test_stopping_the_sale_keeps_existing_rights_and_blocks_new_checkout(): void
    {
        $buyer = User::factory()->create();
        $this->payClub($buyer, 1, MembershipTier::Top);

        // Остановка продажи — только sales-рубильник; offer/access остаются ON.
        config()->set('features.membership_three_tier_sales', false);

        $tariff = Tariff::factory()->create([
            'course_id' => $this->clubCourse->id,
            'price' => 5000,
            'membership_months' => 1,
            'membership_tier' => MembershipTier::Top,
            'is_active' => true,
        ]);
        $this->actingAs($buyer->fresh())
            ->get(route('checkout.show', $tariff))
            ->assertStatus(409);

        // Уже купленные права не исчезают.
        $this->actingAs($buyer->fresh())->get('/dvaram/concordance')->assertOk();
        $this->actingAs($buyer->fresh())
            ->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))
            ->assertRedirect(self::EMBED);

        $this->actingAs(User::factory()->create())->get('/dvaram/concordance')->assertForbidden();

        $legacy = User::factory()->create();
        app(ClubMembershipService::class)->grantManualPeriod(
            $legacy,
            1,
            ClubMembership::SOURCE_MANUAL,
            MembershipTier::Club,
        );

        // Клубные инструменты (конкорданс) остаются за Шикшей; sales-пауза
        // не отбирает и их.
        $this->actingAs($legacy)->get('/dvaram/concordance')->assertOk();
    }

    public function test_library_opens_for_offer_member_without_exposing_unowned_courses(): void
    {
        config()->set('features.cabinet_hybrid', true);

        $top = User::factory()->create();
        $this->payClub($top, 1, MembershipTier::Top);

        $unowned = Course::factory()->create(['title' => 'Чужой курс вне полки']);

        $this->actingAs($top->fresh())
            ->get(route('student.library'))
            ->assertOk()
            ->assertDontSee($unowned->title);
    }

    public function test_offer_keeps_staff_library_navigation_without_granting_archive_playback(): void
    {
        config()->set('features.cabinet_hybrid', true);
        $manager = User::factory()->create(['role' => Roles::MANAGER]);

        $this->actingAs($manager)->get(route('student.library'))->assertOk();
        $this->get($this->gateUrl($this->shelfCourse, $this->shelfLesson))->assertNotFound();
        $this->assertFalse(app(ClubEntitlement::class)->allows(null, 'recordings'));
    }

    public function test_flag_off_keeps_library_navigation_for_a_prior_purchase_with_an_expired_window(): void
    {
        config()->set([
            'features.membership_three_tier_offer' => false,
            'features.cabinet_hybrid' => true,
            'features.course_access_windows' => true,
            'membership.ladder_v2.override' => true,
        ]);
        $user = User::factory()->create();
        $group = $this->enrollInOrdinaryCourse($user);
        $course = Course::query()->whereHas('groups', fn ($query) => $query->whereKey($group->id))->sole();
        CourseAccessWindow::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'ends_at' => now()->subDay(),
        ]);

        $this->actingAs($user)->get(route('student.library'))->assertOk();
        config()->set('features.membership_three_tier_offer', true);
        $this->get(route('student.library'))->assertRedirect(route('membership.upgrade', ['from' => 'library']));
    }

    public function test_offer_mode_keeps_library_navigation_for_active_legacy_basic_without_recordings(): void
    {
        config()->set('features.cabinet_hybrid', true);

        $basic = User::factory()->create();
        app(ClubMembershipService::class)->grantManualPeriod(
            $basic,
            1,
            ClubMembership::SOURCE_MANUAL,
            MembershipTier::Basic,
        );

        $entitlement = app(ClubEntitlement::class);

        $this->assertTrue($entitlement->hasEntitlingTier($basic, MembershipTier::Basic));
        $this->assertTrue($entitlement->allows($basic, 'library'));
        $this->assertFalse($entitlement->allows($basic, 'recordings'));
        $this->assertTrue($entitlement->canOpenLibrary($basic));

        $this->actingAs($basic->fresh())
            ->get(route('student.library'))
            ->assertOk();

        // Новые Шикша и Чандала не получают архивную библиотеку от этой
        // совместимости: Basic — единственный тир, который она возвращает.
        $club = User::factory()->create();
        $this->payClub($club, 1, MembershipTier::Club);
        $free = User::factory()->create();

        $this->assertFalse($entitlement->canOpenLibrary($club->fresh()));
        $this->assertFalse($entitlement->allows($club->fresh(), 'recordings'));
        $this->assertFalse($entitlement->canOpenLibrary($free));
    }

    public function test_offer_mode_expired_basic_and_flag_off_keep_prior_library_boundary(): void
    {
        $expiredBasic = User::factory()->create();
        $expired = app(ClubMembershipService::class)->grantManualPeriod(
            $expiredBasic,
            1,
            ClubMembership::SOURCE_MANUAL,
            MembershipTier::Basic,
        );
        $expired->forceFill([
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subMonth(),
            'grace_until' => now()->subDays(4),
        ])->save();

        $entitlement = app(ClubEntitlement::class);

        $this->assertFalse($entitlement->hasEntitlingTier($expiredBasic, MembershipTier::Basic));
        $this->assertFalse($entitlement->allows($expiredBasic, 'library'));
        $this->assertFalse($entitlement->allows($expiredBasic, 'recordings'));
        $this->assertFalse($entitlement->canOpenLibrary($expiredBasic));

        // OFF — прежний путь: живой Basic открывает библиотеку через
        // allows(), записи остаются за минимумом, а canOpenLibrary не меняется.
        config()->set('features.membership_three_tier_offer', false);

        $activeBasic = User::factory()->create();
        app(ClubMembershipService::class)->grantManualPeriod(
            $activeBasic,
            1,
            ClubMembership::SOURCE_MANUAL,
            MembershipTier::Basic,
        );

        $legacy = app(ClubEntitlement::class);

        $this->assertTrue($legacy->allows($activeBasic, 'library'));
        $this->assertFalse($legacy->allows($activeBasic, 'recordings'));
        $this->assertFalse($legacy->canOpenLibrary($activeBasic));

        $expiredLegacy = User::factory()->create();
        $expiredPeriod = app(ClubMembershipService::class)->grantManualPeriod(
            $expiredLegacy,
            1,
            ClubMembership::SOURCE_MANUAL,
            MembershipTier::Basic,
        );
        $expiredPeriod->forceFill([
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subMonth(),
            'grace_until' => now()->subDays(4),
        ])->save();

        $this->assertFalse(app(ClubEntitlement::class)->allows($expiredLegacy, 'library'));
    }

    public function test_flag_off_retains_configured_recording_minimum_and_reads_stored_periods(): void
    {
        config()->set([
            'features.membership_three_tier_offer' => false,
            'membership.capabilities.recordings' => 'top',
        ]);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->assertFalse(app(ClubEntitlement::class)->allows($user, 'recordings'));
        config()->set('features.club_membership', false);
        $this->assertSame(MembershipTier::Club, app(ClubEntitlement::class)->storedActiveTierFor($user));
    }
}
