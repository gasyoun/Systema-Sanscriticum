<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\BuhlerXxxiSupplement;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class BuhlerXxxiSupplementTest extends TestCase
{
    use RefreshDatabase;

    private Course $club;

    private Course $buhler;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.club_membership', true);
        config()->set('membership.club.course_slug', 'club');
        Storage::fake('local');
        Storage::fake('public');

        $this->club = Course::factory()->create(['slug' => 'club']);
        $this->buhler = Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true,
        ]);
        $this->lesson = Lesson::factory()->create([
            'course_id' => $this->buhler->id,
            'title' => 'Урок XXXI — Имена числительные',
            'is_published' => true,
        ]);
    }

    public function test_only_confirmed_current_club_payment_opens_the_supplement(): void
    {
        Storage::disk('local')->put(BuhlerXxxiSupplement::READY, 'ready');
        Storage::disk('local')->put(BuhlerXxxiSupplement::PATH, 'FIXTURE_PRIVATE_PDF');
        Storage::disk('public')->assertMissing(BuhlerXxxiSupplement::PATH);
        $this->assertNotContains(BuhlerXxxiSupplement::PATH, (array) $this->lesson->attachments);
        $this->get($this->uri())->assertRedirect();

        foreach (['top', 'block', 'manual', 'conditional', 'unpaid', 'future', 'grace-only', 'revoked', 'different payer', 'wrong sku', 'zero amount'] as $case) {
            $user = User::factory()->create();
            $this->makeFixture($user, $case);
            $this->actingAs($user)->get($this->uri())
                ->assertNotFound()->assertDontSee('FIXTURE_PRIVATE_PDF');
            $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render(), $case);
        }

        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $response = $this->actingAs($user)->get($this->uri());
        $response->assertOk()->assertDownload(BuhlerXxxiSupplement::FILENAME)
            ->assertStreamedContent('FIXTURE_PRIVATE_PDF');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString($this->uri(), view('student.partials.membership-status')->render());
    }

    public function test_missing_marker_or_private_file_is_closed_and_ordinary_attachment_is_unchanged(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);

        Storage::disk('local')->put(BuhlerXxxiSupplement::PATH, 'FIXTURE_PRIVATE_PDF');
        $this->get($this->uri())->assertNotFound();
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());

        Storage::disk('local')->put(BuhlerXxxiSupplement::READY, 'ready');
        Storage::disk('local')->delete(BuhlerXxxiSupplement::PATH);
        Storage::disk('public')->put(BuhlerXxxiSupplement::PATH, 'FIXTURE_PUBLIC_DISK');
        $this->get($this->uri())->assertNotFound()->assertDontSee('FIXTURE_PUBLIC_DISK');

        $ordinary = Lesson::factory()->create([
            'course_id' => $this->buhler->id,
            'group_id' => null,
            'is_free' => true,
            'attachments' => ['lesson-materials/ordinary.txt'],
        ]);
        Storage::disk('local')->put('lesson-materials/ordinary.txt', 'ORDINARY_FIXTURE');
        $this->get(route('student.lesson.material', [$this->buhler->slug, $ordinary->id, 'ordinary.txt']))
            ->assertOk()->assertStreamedContent('ORDINARY_FIXTURE');
    }

    public function test_global_membership_toggle_remains_closed_even_when_the_file_is_ready(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        Storage::disk('local')->put(BuhlerXxxiSupplement::READY, 'ready');
        Storage::disk('local')->put(BuhlerXxxiSupplement::PATH, 'FIXTURE_PRIVATE_PDF');
        config()->set('features.club_membership', false);

        $this->actingAs($user)->get($this->uri())
            ->assertNotFound()->assertDontSee('FIXTURE_PRIVATE_PDF');
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());
    }

    private function uri(): string
    {
        return route('student.lesson.material', [$this->buhler->slug, $this->lesson->id, BuhlerXxxiSupplement::FILENAME]);
    }

    private function makeFixture(User $user, string $case): void
    {
        $tier = $case === 'top' ? MembershipTier::Top : MembershipTier::Club;
        $owner = $case === 'different payer' ? User::factory()->create() : $user;
        $payment = $case === 'manual' ? null : Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $owner->id,
            'course_id' => $case === 'block' ? $this->buhler->id : $this->club->id,
            'amount' => $case === 'zero amount' ? 0 : 1,
            'tariff' => match ($case) {
                'block' => 'block_7',
                'top', 'wrong sku' => 'membership_top_1m',
                default => 'membership_club_1m',
            },
            'status' => $case === 'unpaid' ? 'pending' : 'paid',
            'is_conditional' => $case === 'conditional',
        ]));

        if ($case === 'block') {
            return;
        }

        ClubMembership::create([
            'user_id' => $user->id, 'payment_id' => $payment?->id, 'tier_code' => $tier,
            'source' => $payment === null ? ClubMembership::SOURCE_MANUAL : ClubMembership::SOURCE_OFFER_PAYMENT,
            'term_months' => 1, 'grace_days' => 3,
            'starts_at' => $case === 'future' ? now()->addDay() : now()->subDays(2),
            'ends_at' => $case === 'grace-only' ? now()->subDay() : now()->addWeek(),
            'grace_until' => now()->addWeeks(2),
            'revoked_at' => $case === 'revoked' ? now()->subMinute() : null,
        ]);
    }
}
