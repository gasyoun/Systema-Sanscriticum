<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\CourseQuiz;
use App\Models\User;

final class ClubShelfQuizGateTest extends MembershipTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('features.membership_three_tier_offer', true);
        config()->set('features.membership_tiered', true);
        config()->set('features.membership_top', true);
        config()->set('membership.top_archive.course_slugs', [$this->shelfCourse->slug]);
        $this->shelfCourse->forceFill(['club_access_key' => 'block_1'])->save();
    }

    public function test_block_shelf_key_opens_only_that_block_quiz(): void
    {
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);
        $own = $this->quiz(1, 'Свой этап');
        $other = $this->quiz(2, 'Чужой этап');
        $final = $this->quiz(7, 'Итоговый квиз');

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 1]))
            ->assertOk()
            ->assertSee('Свой этап');

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 2]))
            ->assertNotFound()
            ->assertDontSee('Чужой этап');

        $this->actingAs($user->fresh())
            ->post(route('student.course.quiz.submit', [$this->shelfCourse->slug, 2]), [
                'answers' => [$other->questions()->first()->id => 0],
            ])
            ->assertNotFound();

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 7]))
            ->assertNotFound()
            ->assertDontSee('Итоговый квиз');

        $this->assertSame(0, $other->attempts()->count());
        $this->assertSame(0, $final->attempts()->count());
        $this->assertSame(0, $own->attempts()->count());
    }

    public function test_half_shelf_key_opens_that_block_quiz_only(): void
    {
        $this->shelfCourse->forceFill(['club_access_key' => 'block_2_h1'])->save();
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);
        $this->quiz(1, 'Чужой этап');
        $this->quiz(2, 'Свой этап');

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 2]))
            ->assertOk()
            ->assertSee('Свой этап');

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 1]))
            ->assertNotFound()
            ->assertDontSee('Чужой этап');
    }

    public function test_full_shelf_key_still_opens_another_block_quiz(): void
    {
        $this->shelfCourse->forceFill(['club_access_key' => 'full'])->save();
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);
        $this->quiz(2, 'Чужой этап');

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 2]))
            ->assertOk()
            ->assertSee('Чужой этап');
    }

    public function test_course_group_member_still_opens_another_block_quiz(): void
    {
        $user = User::factory()->create();
        $user->groups()->attach($this->shelfCourse->groups()->firstOrFail()->id);
        $this->quiz(2, 'Чужой этап');

        $this->actingAs($user)
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 2]))
            ->assertOk()
            ->assertSee('Чужой этап');
    }

    private function quiz(int $block, string $title): CourseQuiz
    {
        $quiz = CourseQuiz::create([
            'course_id' => $this->shelfCourse->id,
            'block_number' => $block,
            'title' => $title,
            'pass_score' => 60,
            'is_active' => true,
        ]);
        $quiz->questions()->create([
            'question' => 'Вопрос '.$title,
            'options' => ['Верно', 'Неверно'],
            'correct_option' => 0,
            'sort_order' => 1,
        ]);

        return $quiz;
    }
}
