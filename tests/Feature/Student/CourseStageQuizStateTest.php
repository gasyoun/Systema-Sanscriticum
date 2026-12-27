<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CourseStageQuizStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_stage_quiz_restores_only_valid_old_choices_without_starting_an_attempt(): void
    {
        $student = User::factory()->create();
        $group = Group::create(['name' => 'Синтетическая группа']);
        $student->groups()->attach($group);

        $course = Course::factory()->create(['is_active' => true, 'slug' => 'quiz-answer-state']);
        $course->groups()->attach($group);
        $quiz = CourseQuiz::create([
            'course_id' => $course->id,
            'block_number' => 1,
            'title' => 'Синтетический квиз',
            'pass_score' => 60,
            'is_active' => true,
        ]);
        $ids = [];
        foreach ([1, 2, 3] as $index) {
            $ids[] = $quiz->questions()->create([
                'question' => 'Синтетический вопрос '.$index,
                'options' => ['Первый вариант', 'Второй вариант'],
                'correct_option' => 0,
                'sort_order' => $index,
            ])->getKey();
        }

        $expected = [$ids[0] => '0', $ids[1] => '1'];
        $response = $this->actingAs($student)
            ->withSession(['_old_input' => ['answers' => $expected + [$ids[2] => '4', $ids[2] + 100000 => '1']]])
            ->get(route('student.course.quiz', [$course->slug, $quiz->block_number]))
            ->assertOk();
        $page = new Crawler($response->getContent());

        $checked = $page->filterXPath('//input[@type="radio" and @checked and starts-with(@name, "answers[")]')
            ->each(fn (Crawler $input) => [$input->attr('name'), $input->attr('value')]);
        $this->assertSame([['answers['.$ids[0].']', '0'], ['answers['.$ids[1].']', '1']], $checked);
        $alpine = $page->filterXPath('//*[@x-data and contains(@x-data, "answered:")]');
        $this->assertCount(1, $alpine);
        $this->assertStringContainsString('answered: '.Js::from((object) $expected), $alpine->attr('x-data'));
        $this->assertSame(0, $quiz->attempts()->count());
    }
}
