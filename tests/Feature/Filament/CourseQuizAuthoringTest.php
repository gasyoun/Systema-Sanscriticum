<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\CourseQuizResource;
use App\Filament\Resources\CourseQuizResource\Pages\EditCourseQuiz;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\CourseQuiz;
use App\Models\CourseQuizAttempt;
use App\Models\Group;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class CourseQuizAuthoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_cannot_save_a_correct_answer_that_no_longer_exists(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $teacher = Teacher::factory()->create();
        $author = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);
        $course = Course::factory()->create(['teacher_id' => $teacher->id]);
        CourseBlock::create(['course_id' => $course->id, 'number' => 1, 'title' => 'Этап 1', 'is_active' => true]);
        $quiz = CourseQuiz::create(['course_id' => $course->id, 'block_number' => 1, 'title' => 'Квиз фикстуры', 'pass_score' => 100, 'is_active' => true]);
        $question = $quiz->questions()->create([
            'question' => 'Какой из вариантов — перевод слова dharma?',
            'options' => ['знание', 'действие', 'долг'],
            'correct_option' => 2,
        ]);
        $group = Group::create(['name' => 'Учебная группа фикстуры']);
        $course->groups()->attach($group);
        $student = User::factory()->create();
        $student->groups()->attach($group);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($author)->get(CourseQuizResource::getUrl('edit', ['record' => $quiz]))->assertOk()
            ->assertSee('wire:model.blur="data.questions.', false);
        $form = Livewire::actingAs($author)->test(EditCourseQuiz::class, ['record' => $quiz->getRouteKey()]);
        $key = array_key_first($form->get('data.questions'));
        $form->assertSet("data.questions.{$key}.correct_option", 2);

        // A normal text edit removes the previously selected third option.
        $form->set("data.questions.{$key}.options", "- долг\n\n* знание")
            ->assertSee('1. долг')
            ->call('save');

        $form->assertHasFormErrors(['questions.'.$key.'.correct_option' => 'in'])
            ->assertSee('Выберите правильный ответ из текущего списка вариантов.');
        $this->assertSame(['знание', 'действие', 'долг'], $question->fresh()->options);
        $this->assertSame(2, $question->fresh()->correct_option);

        // Explicitly selecting the first valid option (index 0) allows the save.
        $form->set("data.questions.{$key}.correct_option", '0')->call('save')->assertHasNoFormErrors();
        $this->assertSame(['долг', 'знание'], $question->fresh()->options);
        $this->assertSame(0, $question->fresh()->correct_option);

        $this->actingAs($author)->get(CourseQuizResource::getUrl('edit', ['record' => $quiz]))->assertOk()->assertSee('1. долг');
        $page = $this->actingAs($student)->get(route('student.course.quiz', [$course->slug, 1]))->assertOk();
        $inputs = (new Crawler($page->getContent()))->filter('input[type="radio"][name="answers['.$question->id.']"]');
        $this->assertCount(2, $inputs);
        $answers = [];
        foreach ($inputs as $input) {
            $label = (new Crawler($input->parentNode))->text();
            $answers[$label] = $input->getAttribute('value');
        }
        $this->assertArrayHasKey('долг', $answers);
        $this->assertArrayHasKey('знание', $answers);
        $this->post(route('student.course.quiz.submit', [$course->slug, 1]), ['answers' => [$question->id => $answers['знание']]])
            ->assertOk()->assertSee('Не то');
        $this->post(route('student.course.quiz.submit', [$course->slug, 1]), ['answers' => [$question->id => $answers['долг']]])
            ->assertOk()->assertSee('Зачёт');
        $this->assertSame([0, 1], CourseQuizAttempt::query()->where('user_id', $student->id)->orderBy('id')->pluck('score')->all());
    }
}
