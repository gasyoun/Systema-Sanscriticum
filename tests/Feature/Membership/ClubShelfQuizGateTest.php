<?php

declare(strict_types=1);

namespace Tests\Feature\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\CourseQuiz;
use App\Models\CourseQuizAttempt;
use App\Models\Group;
use App\Models\PromoCode;
use App\Models\Schedule;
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
        CourseBlock::create(['course_id' => $this->shelfCourse->id, 'number' => 1, 'title' => 'Блок 1']);
        CourseBlock::create(['course_id' => $this->shelfCourse->id, 'number' => 2, 'title' => 'Блок 2']);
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

        $this->actingAs($user->fresh())
            ->post(route('student.course.quiz.submit', [$this->shelfCourse->slug, 1]), [
                'answers' => [$own->questions()->firstOrFail()->id => 0],
            ])
            ->assertOk()
            ->assertSee('Свой этап');

        $this->assertSame(1, $own->attempts()->count());
        $this->assertTrue((bool) $own->attempts()->firstOrFail()->passed);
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

        $own = $this->shelfCourse->quizzes()->where('block_number', 2)->firstOrFail();
        $this->actingAs($user->fresh())
            ->post(route('student.course.quiz.submit', [$this->shelfCourse->slug, 2]), [
                'answers' => [$own->questions()->firstOrFail()->id => 0],
            ])
            ->assertOk()
            ->assertSee('Свой этап');

        $this->assertSame(1, $own->attempts()->count());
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

    public function test_partial_shelf_key_does_not_award_final_rewards_when_blocks_are_missing(): void
    {
        $this->shelfCourse->blocks()->delete();
        $this->shelfCourse->forceFill(['club_access_key' => 'block_2'])->save();

        $grammar = Course::factory()->create(['is_active' => true, 'title' => 'Грамматика финала']);
        $trial = Course::factory()->create(['is_active' => true, 'title' => 'Пробный курс финала']);
        config()->set('mini_courses.grammar_course_id', $grammar->id);
        config()->set('mini_courses.trial_course_id', $trial->id);
        $trialGroup = Group::create(['name' => 'Пробная группа финала']);
        $trial->groups()->attach($trialGroup->id);
        Schedule::create([
            'title' => 'Пробное занятие финала',
            'course_id' => $trial->id,
            'group_id' => $trialGroup->id,
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHours(2),
        ]);

        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);
        $quiz = $this->quiz(2, 'Итог без блоков');
        $questionId = $quiz->questions()->firstOrFail()->id;

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 2]))
            ->assertNotFound()
            ->assertDontSee('Итог без блоков');

        $this->actingAs($user->fresh())
            ->post(route('student.course.quiz.submit', [$this->shelfCourse->slug, 2]), [
                'answers' => [$questionId => 0],
            ])
            ->assertNotFound();

        CourseQuizAttempt::create([
            'user_id' => $user->id,
            'course_quiz_id' => $quiz->id,
            'score' => 1,
            'total' => 1,
            'passed' => true,
            'answers' => [$questionId => 0],
        ]);

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 2]))
            ->assertNotFound();

        $this->assertSame(1, $quiz->attempts()->count());
        $this->assertFalse(PromoCode::query()->where('code', 'PREP50-'.$user->id)->exists());
        $this->assertFalse($user->fresh()->groups()->whereKey($trialGroup->id)->exists());
    }

    public function test_full_shelf_key_still_opens_a_final_quiz_when_blocks_are_missing(): void
    {
        $this->shelfCourse->blocks()->delete();
        $this->shelfCourse->forceFill(['club_access_key' => 'full'])->save();
        $user = User::factory()->create();
        $this->payClub($user, 1, MembershipTier::Top);
        $this->quiz(2, 'Итог без блоков');

        $this->actingAs($user->fresh())
            ->get(route('student.course.quiz', [$this->shelfCourse->slug, 2]))
            ->assertOk()
            ->assertSee('Итог без блоков');

        $grammar = Course::factory()->create(['is_active' => true, 'title' => 'Грамматика полного финала']);
        $trial = Course::factory()->create(['is_active' => true, 'title' => 'Пробный курс полного финала']);
        config()->set('mini_courses.grammar_course_id', $grammar->id);
        config()->set('mini_courses.trial_course_id', $trial->id);
        $trialGroup = Group::create(['name' => 'Пробная группа полного финала']);
        $trial->groups()->attach($trialGroup->id);
        Schedule::create([
            'title' => 'Пробное занятие полного финала',
            'course_id' => $trial->id,
            'group_id' => $trialGroup->id,
            'start' => now()->addDay(),
            'end' => now()->addDay()->addHours(2),
        ]);

        $quiz = $this->shelfCourse->quizzes()->where('block_number', 2)->firstOrFail();
        $this->actingAs($user->fresh())
            ->post(route('student.course.quiz.submit', [$this->shelfCourse->slug, 2]), [
                'answers' => [$quiz->questions()->firstOrFail()->id => 0],
            ])
            ->assertOk()
            ->assertSee('Итог без блоков');

        $this->assertSame(1, $quiz->attempts()->count());
        $this->assertTrue(PromoCode::query()->where('code', 'PREP50-'.$user->id)->exists());
        $this->assertTrue($user->fresh()->groups()->whereKey($trialGroup->id)->exists());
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
