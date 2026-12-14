<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\User;
use App\Services\Membership\ClubEntitlement;

final class TopArchiveAllowlistTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.membership_tiered', true);
        config()->set('features.membership_three_tier_offer', true);
        config()->set('membership.top_archive.course_slugs', ['grammatika-po-biulleru-gr27']);
    }

    public function test_top_opens_only_the_explicit_allowlist(): void
    {
        $allowed = Course::factory()->create([
            'slug' => 'grammatika-po-biulleru-gr27',
            'club_included' => true,
        ]);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);

        $entitlement = app(ClubEntitlement::class);

        $this->assertTrue($entitlement->coversCourse($user, $allowed));
        $this->assertFalse($entitlement->coversCourse($user, $this->shelfCourse));

        $shelfIds = $entitlement->shelfFor($user)->pluck('id')->all();
        $this->assertContains($allowed->id, $shelfIds);
        $this->assertNotContains($this->shelfCourse->id, $shelfIds);
    }

    public function test_the_allowlist_does_not_touch_legacy_club_access(): void
    {
        config()->set('features.membership_three_tier_offer', false);

        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $entitlement = app(ClubEntitlement::class);

        $this->assertTrue($entitlement->coversCourse($user, $this->shelfCourse));
        $this->assertContains($this->shelfCourse->id, $entitlement->shelfFor($user)->pluck('id')->all());
    }

    public function test_an_empty_allowlist_opens_nothing_to_top(): void
    {
        config()->set('membership.top_archive.course_slugs', []);

        Course::factory()->create([
            'slug' => 'grammatika-po-biulleru-gr27',
            'club_included' => true,
        ]);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);

        $this->assertEmpty(app(ClubEntitlement::class)->shelfFor($user));
    }

    /**
     * Прод 14-12-2026: в дефолтном списке оказались курсы с club_included=0,
     * и Арий не открывал ничего. Явный список — источник правды.
     */
    public function test_allowlisted_course_opens_even_when_not_on_the_general_shelf(): void
    {
        $offShelf = Course::factory()->create([
            'slug' => 'grammatika-po-biulleru-gr27',
            'club_included' => false,
        ]);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);

        $entitlement = app(ClubEntitlement::class);

        $this->assertTrue($entitlement->coversCourse($user, $offShelf));
        $this->assertContains($offShelf->id, $entitlement->shelfFor($user)->pluck('id')->all());
    }

    public function test_off_shelf_course_outside_the_allowlist_stays_closed(): void
    {
        $offShelf = Course::factory()->create([
            'slug' => 'some-off-shelf-course',
            'club_included' => false,
        ]);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);

        $entitlement = app(ClubEntitlement::class);

        $this->assertFalse($entitlement->coversCourse($user, $offShelf));
        $this->assertNotContains($offShelf->id, $entitlement->shelfFor($user)->pluck('id')->all());
    }

    /** Клуб не должен получить курс, который открыли только списку Ария. */
    public function test_an_off_shelf_allowlisted_course_is_not_opened_by_club(): void
    {
        $offShelf = Course::factory()->create([
            'slug' => 'grammatika-po-biulleru-gr27',
            'club_included' => false,
        ]);
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Club);

        $this->assertFalse(app(ClubEntitlement::class)->coversCourse($user, $offShelf));
    }
}
