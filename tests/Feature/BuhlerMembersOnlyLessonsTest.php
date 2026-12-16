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
use App\Services\Membership\BuhlerMembersOnlyLessons;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BuhlerMembersOnlyLessonsTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Course $clubCourse;

    private Group $group;

    /** @var list<Lesson> */
    private array $memberLessons = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.club_membership', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_three_tier_offer', true);

        $this->student = User::factory()->create();
        $this->course = Course::factory()->create(['slug' => BuhlerLessonPages::COURSE_SLUG]);
        $this->clubCourse = Course::factory()->create(['slug' => 'club']);
        $this->group = Group::factory()->create();

        $this->course->groups()->attach($this->group->id);
        $this->student->groups()->attach($this->group->id);

        Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'amount' => 16_000,
            'tariff' => 'block_6-7',
            'status' => 'paid',
            'start_block' => 6,
            'end_block' => 7,
        ]);

        Lesson::factory()->create([
            'course_id' => $this->course->id,
            'group_id' => $this->group->id,
            'block_number' => 6,
            'title' => 'REGULAR_BUHLER_LESSON',
        ]);

        $markers = ['MEMBER_MARKER_XXX', 'MEMBER_MARKER_XXXI'];
        foreach (array_values(BuhlerLessonPages::pages()) as $index => $page) {
            $this->memberLessons[] = Lesson::factory()->create([
                'course_id' => $this->course->id,
                'group_id' => $this->group->id,
                'block_number' => $page['block'],
                'title' => $page['title'],
                'content_html' => '<p>'.$markers[$index].'</p>',
            ]);
        }
    }

    public function test_a_paid_block_does_not_open_the_member_notes(): void
    {
        foreach ($this->memberLessons as $lesson) {
            $response = $this->actingAs($this->student)->get(
                route('student.lesson', [$this->course->slug, $lesson->id]),
            );

            $response->assertRedirect(route('student.course', $this->course->slug));
            $response->assertSessionHas('error');
            $this->assertStringContainsString('подписке', (string) session('error'));
        }
    }

    public function test_a_normal_paid_lesson_still_opens(): void
    {
        $lesson = Lesson::where('title', 'REGULAR_BUHLER_LESSON')->firstOrFail();

        $this->actingAs($this->student)
            ->get(route('student.lesson', [$this->course->slug, $lesson->id]))
            ->assertOk();
    }

    public function test_an_active_club_membership_opens_both_notes(): void
    {
        $this->giveMembership(MembershipTier::Club, 'membership_club_1m');

        foreach (['MEMBER_MARKER_XXX', 'MEMBER_MARKER_XXXI'] as $marker) {
            $lesson = Lesson::where('content_html', 'like', '%'.$marker.'%')->firstOrFail();

            $this->actingAs($this->student)
                ->get(route('student.lesson', [$this->course->slug, $lesson->id]))
                ->assertOk()
                ->assertSee($marker, false);
        }
    }

    public function test_an_active_top_membership_opens_both_notes(): void
    {
        $this->giveMembership(MembershipTier::Top, 'membership_top_1m');

        foreach (['MEMBER_MARKER_XXX', 'MEMBER_MARKER_XXXI'] as $marker) {
            $lesson = Lesson::where('content_html', 'like', '%'.$marker.'%')->firstOrFail();

            $this->actingAs($this->student)
                ->get(route('student.lesson', [$this->course->slug, $lesson->id]))
                ->assertOk()
                ->assertSee($marker, false);
        }
    }

    public function test_the_course_list_hides_the_notes_without_a_membership(): void
    {
        $this->actingAs($this->student)
            ->get(route('student.course', $this->course->slug))
            ->assertOk()
            ->assertSee('REGULAR_BUHLER_LESSON')
            ->assertDontSee('MEMBER_MARKER_XXX');
    }

    public function test_the_course_list_shows_the_notes_to_a_member(): void
    {
        $this->giveMembership(MembershipTier::Club, 'membership_club_1m');

        $response = $this->actingAs($this->student)
            ->get(route('student.course', $this->course->slug))
            ->assertOk();

        foreach (BuhlerLessonPages::pages() as $page) {
            $response->assertSee($page['title']);
        }
    }

    public function test_the_same_title_on_another_course_is_not_treated_as_member_only(): void
    {
        $other = Course::factory()->create(['slug' => 'another-course']);
        $lesson = Lesson::factory()->create([
            'course_id' => $other->id,
            'title' => BuhlerLessonPages::pages()[0]['title'],
        ]);

        $this->assertFalse(app(BuhlerMembersOnlyLessons::class)->contains($lesson));
    }

    private function giveMembership(MembershipTier $tier, string $key): void
    {
        // Payment::booted() syncs the live period from this paid SKU. Creating
        // the period manually here would collide on club_memberships.payment_id.
        Payment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->clubCourse->id,
            'amount' => 2000,
            'tariff' => $key,
            'status' => 'paid',
        ]);

        $this->assertTrue(
            ClubMembership::query()
                ->where('user_id', $this->student->id)
                ->where('tier_code', $tier)
                ->exists(),
            'The paid SKU must create a live membership period.',
        );
    }
}
