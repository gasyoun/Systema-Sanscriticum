<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\CourseQuizQuestion;
use App\Models\Group;
use App\Models\PromoCode;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InactiveGrammarQuizPromoTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_grammar_course_does_not_receive_a_final_quiz_promo(): void
    {
        [$user, $course, $quiz, $question, $grammar] = $this->fixture(grammarActive: false);

        $this->actingAs($user)
            ->post(
                route('student.course.quiz.submit', [$course->slug, $quiz->block_number]),
                ['answers' => [$question->id => 0]],
            )
            ->assertOk()
            ->assertDontSee('PREP50-'.$user->id)
            ->assertDontSee(route('shop.course.show', $grammar->slug), false)
            ->assertDontSee('Выбрать тариф грамматики');

        $this->assertSame(0, PromoCode::query()->where('course_id', $grammar->id)->count());
    }

    public function test_active_grammar_course_still_receives_a_final_quiz_promo(): void
    {
        [$user, $course, $quiz, $question, $grammar] = $this->fixture(grammarActive: true);

        $this->actingAs($user)
            ->post(
                route('student.course.quiz.submit', [$course->slug, $quiz->block_number]),
                ['answers' => [$question->id => 0]],
            )
            ->assertOk()
            ->assertSee('PREP50-'.$user->id)
            ->assertSee(route('shop.course.show', $grammar->slug), false);

        $this->assertSame(1, PromoCode::query()->where('course_id', $grammar->id)->count());
    }

    public function test_hidden_active_grammar_course_still_receives_a_final_quiz_promo(): void
    {
        [$user, $course, $quiz, $question, $grammar] = $this->fixture(grammarActive: true);
        $grammar->update(['is_visible' => false]);

        $this->actingAs($user)
            ->post(
                route('student.course.quiz.submit', [$course->slug, $quiz->block_number]),
                ['answers' => [$question->id => 0]],
            )
            ->assertOk()
            ->assertSee('PREP50-'.$user->id);

        $this->assertSame(1, PromoCode::query()->where('course_id', $grammar->id)->count());
    }

    public function test_archived_grammar_course_still_shows_an_active_trial_invite(): void
    {
        [$user, $course, $quiz, $question] = $this->fixture(grammarActive: false);

        $trialCourse = Course::factory()->create(['is_active' => true, 'title' => 'Напевный санскрит']);
        $trialGroup = Group::create(['name' => 'G-grammar-promo-trial']);
        $trialCourse->groups()->attach($trialGroup);
        $event = Schedule::create([
            'title' => 'Живое занятие',
            'course_id' => $trialCourse->id,
            'group_id' => $trialGroup->id,
            'start' => now()->addDays(3),
            'end' => now()->addDays(3)->addHours(2),
        ]);
        config(['mini_courses.trial_course_id' => $trialCourse->id]);

        $this->actingAs($user)
            ->post(
                route('student.course.quiz.submit', [$course->slug, $quiz->block_number]),
                ['answers' => [$question->id => 0]],
            )
            ->assertOk()
            ->assertDontSee('PREP50-'.$user->id)
            ->assertSee(route('class.join', $event), false);
    }

    /**
     * @return array{0: User, 1: Course, 2: CourseQuiz, 3: CourseQuizQuestion, 4: Course}
     */
    private function fixture(bool $grammarActive): array
    {
        $grammar = Course::factory()->create([
            'is_active' => $grammarActive,
            'is_visible' => true,
            'slug' => 'grammar-quiz-promo',
            'title' => 'Грамматика санскрита',
        ]);
        config([
            'mini_courses.grammar_course_id' => $grammar->id,
            'mini_courses.trial_course_id' => 0,
        ]);

        $user = User::factory()->create();
        $group = Group::create(['name' => 'G-grammar-quiz-promo']);
        $user->groups()->attach($group);

        $course = Course::factory()->create(['is_active' => true, 'slug' => 'mini-grammar-quiz-promo']);
        $course->groups()->attach($group);

        $quiz = CourseQuiz::create([
            'course_id' => $course->id,
            'block_number' => 7,
            'title' => 'Итоговый тест',
            'pass_score' => 60,
            'is_active' => true,
        ]);
        $question = CourseQuizQuestion::create([
            'course_quiz_id' => $quiz->id,
            'question' => 'Вопрос?',
            'options' => ['Верно', 'Неверно'],
            'correct_option' => 0,
            'sort_order' => 0,
        ]);

        return [$user, $course, $quiz, $question, $grammar];
    }
}
