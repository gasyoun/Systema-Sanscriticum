<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\CourseQuizQuestion;
use App\Models\Group;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InactiveCourseQuizTrialInviteTest extends TestCase
{
    use RefreshDatabase;

    private const ZOOM = 'https://zoom.example.test/j/quiz-trial-secret';

    public function test_archived_trial_course_is_not_offered_after_final_quiz(): void
    {
        [$user, $course, $quiz, $question, $trialCourse, $trialGroup, $event] = $this->fixture(active: false);

        $response = $this->actingAs($user)->post(
            route('student.course.quiz.submit', [$course->slug, $quiz->block_number]),
            ['answers' => [$question->id => 0]],
        );

        $response->assertOk()
            ->assertDontSee('Вы записаны на ближайшее занятие')
            ->assertDontSee(route('class.join', $event), false)
            ->assertDontSee(self::ZOOM);

        $this->assertFalse($user->fresh()->groups->pluck('id')->contains($trialGroup->id));

        $this->actingAs($user)
            ->get(route('class.join', $event->id))
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/c/'.$trialCourse->slug)
            ->assertNotFound();
    }

    public function test_active_trial_course_is_still_offered_after_final_quiz(): void
    {
        [$user, $course, $quiz, $question, , $trialGroup, $event] = $this->fixture(active: true);

        $this->actingAs($user)
            ->post(
                route('student.course.quiz.submit', [$course->slug, $quiz->block_number]),
                ['answers' => [$question->id => 0]],
            )
            ->assertOk()
            ->assertSee('Вы записаны на ближайшее занятие')
            ->assertSee(route('class.join', $event), false);

        $this->assertTrue($user->fresh()->groups->pluck('id')->contains($trialGroup->id));
    }

    public function test_hidden_active_trial_course_is_still_offered_after_final_quiz(): void
    {
        [$user, $course, $quiz, $question, $trialCourse, $trialGroup, $event] = $this->fixture(active: true);
        $trialCourse->update(['is_visible' => false]);

        $this->actingAs($user)
            ->post(
                route('student.course.quiz.submit', [$course->slug, $quiz->block_number]),
                ['answers' => [$question->id => 0]],
            )
            ->assertOk()
            ->assertSee(route('class.join', $event), false);

        $this->assertTrue($user->fresh()->groups->pluck('id')->contains($trialGroup->id));
    }

    /**
     * @return array{0: User, 1: Course, 2: CourseQuiz, 3: CourseQuizQuestion, 4: Course, 5: Group, 6: Schedule}
     */
    private function fixture(bool $active): array
    {
        $grammar = Course::factory()->create(['is_active' => true]);
        config(['mini_courses.grammar_course_id' => $grammar->id]);

        $user = User::factory()->create();
        $group = Group::create(['name' => 'G-quiz-trial-invite']);
        $user->groups()->attach($group);

        $course = Course::factory()->create(['is_active' => true, 'slug' => 'quiz-trial-invite']);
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

        $trialCourse = Course::factory()->create([
            'is_active' => $active,
            'is_visible' => true,
            'title' => 'Напевный санскрит',
        ]);
        $trialGroup = Group::create(['name' => 'G-usha-invite']);
        $trialCourse->groups()->attach($trialGroup);
        $event = Schedule::create([
            'title' => 'Живое занятие',
            'course_id' => $trialCourse->id,
            'group_id' => $trialGroup->id,
            'start' => now()->addDays(3),
            'end' => now()->addDays(3)->addHours(2),
            'link' => self::ZOOM,
        ]);
        config(['mini_courses.trial_course_id' => $trialCourse->id]);

        return [$user, $course, $quiz, $question, $trialCourse, $trialGroup, $event];
    }
}
