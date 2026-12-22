<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Group;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\User;
use App\Services\Membership\BuhlerPupilSupplements;
use App\Services\Membership\PaidShikshaEligibility;
use App\Support\BuhlerLessonPages;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesBuhlerPrivateDisk;
use Tests\TestCase;

final class BuhlerXxxiSupplementTest extends TestCase
{
    use RefreshDatabase;
    use UsesBuhlerPrivateDisk;

    private Course $club;

    private Course $buhler;

    private Lesson $lesson;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.club_membership', true);
        config()->set('membership.club.course_slug', 'club');
        config()->set('buhler_pupil_supplements.runtime_enabled', true);
        Storage::fake('local', ['visibility' => 'private', 'directory_visibility' => 'private']);
        Storage::fake('public');
        $this->fakeBuhlerPrivateDisk();

        $this->bindFixtureRelease();

        $this->club = Course::factory()->create(['slug' => 'club']);
        $this->buhler = Course::factory()->create([
            'id' => 343, 'slug' => BuhlerLessonPages::COURSE_SLUG, 'is_active' => true,
        ]);
        $this->group = $this->stateGroup('27', 30);
        $this->lesson = Lesson::factory()->create([
            'course_id' => $this->buhler->id,
            'id' => BuhlerPupilSupplements::LESSON_ID,
            'title' => 'Урок XXXI — Имена числительные',
            'is_published' => true,
        ]);
    }

    public function test_only_confirmed_current_shiksha_payment_opens_the_supplement(): void
    {
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        Storage::disk('public')->assertMissing(BuhlerPupilSupplements::PATH);
        $this->assertNotContains(BuhlerPupilSupplements::PATH, (array) $this->lesson->attachments);
        $this->get($this->uri())->assertRedirect();

        foreach (['block', 'manual', 'conditional', 'unpaid', 'future', 'grace-only', 'revoked', 'different payer', 'wrong sku', 'zero amount', 'legacy sku', 'foreign term', 'missing stamp', 'string stamp', 'generic period'] as $case) {
            $user = User::factory()->create();
            $this->makeFixture($user, $case);
            $this->actingAs($user)->get($this->uri())
                ->assertNotFound()->assertDontSee('FIXTURE_PRIVATE_PDF');
            $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render(), $case);
        }

        foreach (['club', 'top'] as $tier) {
            $user = User::factory()->create();
            $this->makeFixture($user, $tier);
            $response = $this->actingAs($user)->get($this->uri());
            $response->assertOk()->assertDownload(BuhlerPupilSupplements::FILENAME)
                ->assertStreamedContent('FIXTURE_PRIVATE_PDF');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString($this->uri(), view('student.partials.membership-status')->render());
        }
    }

    public function test_actual_order_creation_and_late_settlement_preserve_offer_origin(): void
    {
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');

        foreach ([[false, 'club'], [true, 'club'], [false, 'top'], [true, 'top']] as [$offerAtOrder, $tier]) {
            $user = User::factory()->create();
            config()->set('features.membership_three_tier_offer', $offerAtOrder);
            $user->groups()->syncWithoutDetaching([$this->group->id]);
            $payment = Payment::create([
                'user_id' => $user->id, 'course_id' => $this->club->id,
                'amount' => $tier === 'top' ? 5000 : 2000, 'tariff' => "membership_{$tier}_1m", 'status' => 'pending',
            ]);
            $this->assertSame($offerAtOrder, $payment->fresh()->claim_meta['membership_offer'] ?? false);
            $this->actingAs($user)->get($this->uri())->assertNotFound();
            // Both are settled after activation: the identical SKU, amount and current
            // rollout flag cannot tell a new Shiksha purchase from pre-offer Club.
            config()->set('features.membership_three_tier_offer', true);
            $payment->update(['status' => 'paid']);
            $period = ClubMembership::query()->where('payment_id', $payment->id)->sole();
            $this->assertSame($offerAtOrder ? ClubMembership::SOURCE_OFFER_PAYMENT : ClubMembership::SOURCE_PAYMENT, $period->source);
            $response = $this->actingAs($user->fresh())->get($this->uri());
            $card = view('student.partials.membership-status')->render();
            if ($offerAtOrder) {
                $response->assertOk()->assertStreamedContent('FIXTURE_PRIVATE_PDF');
                $this->assertStringContainsString($this->uri(), $card);
            } else {
                $response->assertNotFound()->assertDontSee('FIXTURE_PRIVATE_PDF');
                $this->assertStringNotContainsString($this->uri(), $card);
            }
        }
    }

    public function test_missing_marker_or_private_file_is_closed_and_ordinary_attachment_is_unchanged(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);

        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        $this->get($this->uri())->assertNotFound();
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());

        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
        Storage::disk('buhler-private')->delete(BuhlerPupilSupplements::PATH);
        Storage::disk('public')->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PUBLIC_DISK');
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

    public function test_shared_local_pdf_and_marker_are_never_a_fallback(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);
        $local = Storage::disk('local');
        chmod($local->path(''), 0770);
        try {
            $local->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
            $local->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
            $this->get($this->uri())->assertNotFound();
            $disk = Storage::disk('buhler-private');
            $disk->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
            $disk->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
            $this->get($this->uri())->assertOk()->assertStreamedContent('FIXTURE_PRIVATE_PDF');
            chmod($disk->path(''), 0770);
            $this->get($this->uri())->assertNotFound();
        } finally {
            chmod($local->path(''), 0700);
        }
    }

    public function test_global_membership_toggle_remains_closed_even_when_the_file_is_ready(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        config()->set('features.club_membership', false);

        $this->actingAs($user)->get($this->uri())
            ->assertNotFound()->assertDontSee('FIXTURE_PRIVATE_PDF');
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());
    }

    public function test_ready_marker_and_served_bytes_are_both_bound_to_the_reviewed_release(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);
        $disk = Storage::disk('buhler-private');
        $disk->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        $digest = hash('sha256', 'FIXTURE_PRIVATE_PDF');

        foreach (['ready', hash('sha256', 'OLD_HINT_BANK')] as $marker) {
            $disk->put(BuhlerPupilSupplements::READY, $marker);
            $this->get($this->uri())->assertNotFound();
            $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());
        }

        $disk->put(BuhlerPupilSupplements::READY, $digest."\n");
        $accepted = $this->get($this->uri())->assertOk();
        $disk->put(BuhlerPupilSupplements::PATH, 'OLD_HINT_BANK');
        $accepted->assertStreamedContent('FIXTURE_PRIVATE_PDF'); // never reopens the replaced path
        $this->get($this->uri())->assertNotFound()->assertDontSee('OLD_HINT_BANK');
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());

        // Even a self-consistent pair is not the reviewed release.
        $disk->put(BuhlerPupilSupplements::READY, hash('sha256', 'OLD_HINT_BANK'));
        $this->get($this->uri())->assertNotFound();

        // Remove the test-only binding: a matching synthetic pair must not pass production defaults.
        $this->app->forgetInstance(BuhlerPupilSupplements::class);
        $disk->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        $disk->put(BuhlerPupilSupplements::READY, $digest);
        $this->get($this->uri())->assertNotFound();
    }

    public function test_a_different_lesson_id_with_the_same_title_cannot_receive_the_supplement(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        $other = Lesson::factory()->create([
            'course_id' => $this->buhler->id, 'title' => $this->lesson->title, 'is_published' => true,
        ]);
        $this->get(route('student.lesson.material', [$this->buhler->slug, $other->id, BuhlerPupilSupplements::FILENAME]))->assertNotFound();
        $this->lesson->update(['is_published' => false]);
        $this->get($this->uri())->assertNotFound();
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());
    }

    public function test_fully_refunded_paid_order_with_a_current_period_is_not_a_purchase(): void
    {
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
        Storage::disk('buhler-private')->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        foreach ([[false, 'club'], [true, 'club'], [false, 'top'], [true, 'top']] as [$enforced, $tier]) {
            config()->set('features.money_refund_access_rules', $enforced);
            $user = User::factory()->create();
            $this->makeFixture($user, $tier);
            $this->actingAs($user)->get($this->uri())->assertOk();
            $payment = Payment::query()->where('user_id', $user->id)->sole();
            Payment::withoutEvents(fn () => Payment::create([
                'user_id' => $user->id, 'course_id' => $this->club->id,
                'amount' => -$payment->amount, 'tariff' => 'Расход', 'status' => 'paid',
                'refund_of_payment_id' => $payment->id,
            ]));
            $this->get($this->uri())->assertNotFound()->assertDontSee('FIXTURE_PRIVATE_PDF');
            $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());
        }
    }

    private function stateGroup(string $name, int $frontier): Group
    {
        $g = Group::unguarded(fn () => Group::create(array_filter([
            'id' => $name === '27' ? 81 : null, 'name' => 'Test Buhler '.$name, 'status' => Group::STATUS_ACTIVE,
        ])));
        $this->buhler->groups()->attach($g->id);
        DB::table('buhler_cohort_release_states')->insert([
            'course_id' => $this->buhler->id, 'group_id' => $g->id, 'live_course_id' => $this->buhler->id, 'live_group_id' => $g->id, 'edition_key' => 'buhler-ru-1923',
            'last_completed_chapter' => $frontier, 'generation' => 1, 'enabled' => true,
            'confirmed_at' => now(), 'evidence_ref' => 'test-fixture', 'actor_id' => User::factory()->create()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $g;
    }

    public function test_xxxii_has_its_own_verified_card_no_fake_lesson_and_no_borrowed_membership(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);
        $d = Storage::disk('buhler-private');
        $d->put(BuhlerPupilSupplements::SECOND_PATH, 'FIXTURE_PUPIL_XXXII');
        $uri = route('student.buhler.pupil-supplement', ['chapter' => 32]);
        $this->get($uri)->assertNotFound();
        $d->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PUPIL_XXXII'));
        $this->get($uri)->assertNotFound(); // The XXXI marker cannot release XXXII.
        $d->put(BuhlerPupilSupplements::SECOND_READY, hash('sha256', 'FIXTURE_PUPIL_XXXII'));
        $response = $this->get($uri)->assertOk()->assertDownload(BuhlerPupilSupplements::SECOND_FILENAME);
        $d->put(BuhlerPupilSupplements::SECOND_PATH, 'OLD_ANSWER_BANK');
        $response->assertStreamedContent('FIXTURE_PUPIL_XXXII');
        $this->get($uri)->assertNotFound();
        $d->put(BuhlerPupilSupplements::SECOND_PATH, 'FIXTURE_PUPIL_XXXII');
        $this->assertStringContainsString($uri, view('student.partials.membership-status')->render());
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());
        $this->get('/dvaram/buhler/chapters/33/conditions')->assertNotFound();
        $this->get(route('student.lesson.material', [$this->buhler->slug, $this->lesson->id, BuhlerPupilSupplements::SECOND_FILENAME]))->assertNotFound();

        $earlier = $this->stateGroup('other', 30);
        $user->groups()->sync([$earlier->id]);
        $this->get($uri)->assertNotFound();
        $this->assertStringNotContainsString($uri, view('student.partials.membership-status')->render());
        $user->groups()->detach();
        $this->get($uri)->assertNotFound();
        $user->groups()->attach($this->group->id);
        ClubMembership::where('user_id', $user->id)->update(['revoked_at' => now()]);
        $this->get($uri)->assertNotFound();
        $this->assertStringNotContainsString($uri, view('student.partials.membership-status')->render());
    }

    public function test_sold_period_and_immutable_sku_must_match_both_tier_and_term(): void
    {
        $check = app(PaidShikshaEligibility::class);
        foreach ([
            [MembershipTier::Top, 3, 'membership_top_3m', true],
            [MembershipTier::Top, 12, 'membership_top_12m', true],
            [MembershipTier::Club, 3, 'membership_club_3m', true],
            [MembershipTier::Club, 12, 'membership_club_12m', true],
            [MembershipTier::Top, 1, 'membership_club_1m', false],
            [MembershipTier::Club, 1, 'membership_top_1m', false],
            [MembershipTier::Top, 3, 'membership_top_1m', false],
            [MembershipTier::Club, 1, 'membership_club_3m', false],
            [MembershipTier::Top, 2, 'membership_top_2m', false],
            [MembershipTier::Free, 1, 'membership_free_1m', false],
            [MembershipTier::Basic, 1, 'membership_basic_1m', false],
            [MembershipTier::Standard, 12, 'membership_standard_12m', false],
            [MembershipTier::Professional, 12, 'membership_professional_12m', false],
        ] as [$tier, $months, $sku, $expected]) {
            $user = User::factory()->create();
            $this->makeFixture($user, 'club');
            $period = ClubMembership::where('user_id', $user->id)->sole();
            $period->update(['tier_code' => $tier, 'term_months' => $months]);
            Payment::withoutEvents(fn () => $period->payment->update(['tariff' => $sku]));
            $this->assertSame($expected, $check->confirms($user), $tier->value.' '.$months.' '.$sku);
        }
    }

    public function test_paid_top_keeps_the_same_cohort_and_chapter_window_for_xxxii(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'top');
        $this->actingAs($user);
        $disk = Storage::disk('buhler-private');
        $disk->put(BuhlerPupilSupplements::SECOND_READY, hash('sha256', 'FIXTURE_PUPIL_XXXII'));
        $disk->put(BuhlerPupilSupplements::SECOND_PATH, 'FIXTURE_PUPIL_XXXII');
        $uri = route('student.buhler.pupil-supplement', ['chapter' => 32]);
        $this->get($uri)->assertOk()->assertStreamedContent('FIXTURE_PUPIL_XXXII');
        $user->groups()->detach();
        $this->get($uri)->assertNotFound();
        $user->groups()->attach($this->group->id);
        $state = (array) DB::table('buhler_cohort_release_states')->where('group_id', $this->group->id)->sole();
        unset($state['id']);
        DB::table('buhler_cohort_release_states')->insert(array_replace($state, [
            'generation' => 2, 'last_completed_chapter' => 29,
        ]));
        $this->get($uri)->assertNotFound()->assertDontSee('FIXTURE_PUPIL_XXXII');
    }

    private function bindFixtureRelease(?string $package = null): void
    {
        $this->app->instance(BuhlerPupilSupplements::class, $this->app->makeWith(
            BuhlerPupilSupplements::class, ['commercialPackageVersion' => $package, 'signatures' => [
                31 => [strlen('FIXTURE_PRIVATE_PDF'), hash('sha256', 'FIXTURE_PRIVATE_PDF')],
                32 => [strlen('FIXTURE_PUPIL_XXXII'), hash('sha256', 'FIXTURE_PUPIL_XXXII')],
            ]]
        ));
    }

    public function test_verified_course_settlement_is_separate_from_shiksha_and_no_raw_full_key_lifts_the_window(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);
        $d = Storage::disk('buhler-private');
        $d->put(BuhlerPupilSupplements::SECOND_READY, hash('sha256', 'FIXTURE_PUPIL_XXXII'));
        $d->put(BuhlerPupilSupplements::SECOND_PATH, 'FIXTURE_PUPIL_XXXII');
        // A newer, teacher-attested correction: XXXII is outside this window.
        $state = (array) DB::table('buhler_cohort_release_states')->where('group_id', $this->group->id)->sole();
        unset($state['id']);
        DB::table('buhler_cohort_release_states')->insert(array_replace($state, [
            'generation' => 2, 'last_completed_chapter' => 29,
        ]));
        $uri = route('student.buhler.pupil-supplement', ['chapter' => 32]);
        $tx = 'bank-synthetic-course-settlement';
        $pay = DB::table('payments')->insertGetId([
            'user_id' => $user->id, 'course_id' => $this->buhler->id, 'group_id' => $this->group->id,
            'tariff' => 'full', 'amount' => 400, 'status' => 'paid', 'first_paid_at' => now()->subDay(),
            'created_at' => now()->subDays(2), 'updated_at' => now()->subDay(), 'is_conditional' => false, 'transaction_id' => $tx,
        ]);
        $this->get($uri)->assertNotFound();
        $actor = User::factory()->create(['role' => Roles::ACCOUNTANT]);
        $package = 'fixture-entire-v3';
        $id = DB::table('buhler_full_settlements')->insertGetId([
            'user_id' => $user->id, 'course_id' => $this->buhler->id, 'group_id' => $this->group->id,
            'edition_key' => 'buhler-ru-1923', 'package_version' => $package, 'due_kopecks' => 40000, 'currency' => 'RUB',
            'agreement_sha256' => hash('sha256', 'fake-contract'), 'reconciliation_sha256' => hash('sha256', 'fake-net'),
            'expected_payments' => 1, 'verified_by' => $actor->id, 'verified_at' => now(), 'valid_until' => now()->addHour(),
        ]);
        DB::table('buhler_full_settlement_payments')->insert([
            'settlement_id' => $id, 'payment_id' => $pay, 'amount_kopecks' => 40000,
            'transaction_sha256' => hash('sha256', $tx), 'cash_evidence_sha256' => hash('sha256', 'fake-receipt'),
        ]);
        $this->get($uri)->assertNotFound(); // Production has no approved commercial package mapping yet.
        $this->bindFixtureRelease($package);
        $this->get($uri)->assertOk()->assertStreamedContent('FIXTURE_PUPIL_XXXII');
        $this->assertStringContainsString($uri, view('student.partials.membership-status')->render());
        ClubMembership::where('user_id', $user->id)->update(['revoked_at' => now()]);
        $this->get($uri)->assertNotFound(); // full tuition cannot replace paid Shiksha.
    }

    public function test_runtime_stays_off_even_with_all_other_receipts_and_ownership_correct(): void
    {
        $user = User::factory()->create();
        $this->makeFixture($user, 'club');
        $this->actingAs($user);
        $d = Storage::disk('buhler-private');
        $d->put(BuhlerPupilSupplements::READY, hash('sha256', 'FIXTURE_PRIVATE_PDF'));
        $d->put(BuhlerPupilSupplements::PATH, 'FIXTURE_PRIVATE_PDF');
        $this->get($this->uri())->assertOk();
        config()->set('buhler_pupil_supplements.runtime_enabled', false);
        $this->get($this->uri())->assertNotFound();
        $this->assertStringNotContainsString($this->uri(), view('student.partials.membership-status')->render());
        config()->set('buhler_pupil_supplements.runtime_enabled', true);
        chmod($d->path(BuhlerPupilSupplements::PATH), 0644);
        $this->get($this->uri())->assertNotFound();
    }

    public function test_generic_homework_material_and_transcript_reject_accidentally_listed_reserved_files(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $ordinary = Lesson::factory()->create(['course_id' => $this->buhler->id, 'group_id' => null, 'is_free' => true]);
        foreach ([
            BuhlerPupilSupplements::PATH, 'private-cabinet-staging/buhler-xxxii/conditions.pdf',
            'paid-supplements/buhler-xxxi/ready-v1', 'lesson-materials/'.BuhlerPupilSupplements::SECOND_FILENAME,
        ] as $stored) {
            foreach (['local', 'public'] as $disk) {
                Storage::disk($disk)->put($stored, 'SYNTHETIC_RESERVED');
            }
            $ordinary->update(['attachments' => [$stored], 'homework_attachments' => [$stored], 'transcript_file' => $stored]);
            foreach (['student.lesson.material', 'student.lesson.homework-file'] as $route) {
                $this->get(route($route, [$this->buhler->slug, $ordinary->id, basename($stored)]))
                    ->assertNotFound()->assertDontSee('SYNTHETIC_RESERVED');
            }
            $this->get(route('student.lesson.transcript', [$this->buhler->slug, $ordinary->id]))
                ->assertNotFound()->assertDontSee('SYNTHETIC_RESERVED');
        }
    }

    private function uri(): string
    {
        return route('student.lesson.material', [$this->buhler->slug, $this->lesson->id, BuhlerPupilSupplements::FILENAME]);
    }

    private function makeFixture(User $user, string $case): void
    {
        $user->groups()->syncWithoutDetaching([$this->group->id]);
        $tier = $case === 'top' ? MembershipTier::Top : MembershipTier::Club;
        $owner = $case === 'different payer' ? User::factory()->create() : $user;
        $payment = $case === 'manual' ? null : Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $owner->id,
            'course_id' => $case === 'block' ? $this->buhler->id : $this->club->id,
            'amount' => $case === 'zero amount' ? 0 : 1,
            'tariff' => match ($case) {
                'block' => 'block_7',
                'legacy sku' => 'club_1m',
                'foreign term' => 'membership_club_2m',
                'top', 'wrong sku' => 'membership_top_1m',
                default => 'membership_club_1m',
            },
            'claim_meta' => ['membership_offer' => match ($case) {
                'missing stamp' => null,
                'string stamp' => 'true',
                default => true,
            }],
            'status' => $case === 'unpaid' ? 'pending' : 'paid',
            'is_conditional' => $case === 'conditional',
        ]));

        if ($case === 'block') {
            return;
        }

        ClubMembership::create([
            'user_id' => $user->id, 'payment_id' => $payment?->id, 'tier_code' => $tier,
            'source' => match ($case) {
                'manual' => ClubMembership::SOURCE_MANUAL,
                'generic period' => ClubMembership::SOURCE_PAYMENT,
                default => ClubMembership::SOURCE_OFFER_PAYMENT,
            },
            'term_months' => 1, 'grace_days' => 3,
            'starts_at' => $case === 'future' ? now()->addDay() : now()->subDays(2),
            'ends_at' => $case === 'grace-only' ? now()->subDay() : now()->addWeek(),
            'grace_until' => now()->addWeeks(2),
            'revoked_at' => $case === 'revoked' ? now()->subMinute() : null,
        ]);
    }
}
