<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\HomeworkReviewedMail;
use App\Models\Course;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\LessonAccessGrant;
use App\Models\Payment;
use App\Models\Teacher;
use App\Models\User;
use App\Services\HomeworkService;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * H8812 staging walkthrough for the January 2027 beginner Gītā 1.1 exercise.
 *
 * The exercise package lives in SanskritGrammar
 * (docs/exercises/GITA_1_1_BEGINNER_H8812/, revision h8812.1, rubric
 * h8812.rubric.v1). This test rehearses the *delivery* side on the existing
 * Systema homework flow, with no production write:
 *
 *   1. an eligible learner of the January intake («Грамматика санскрита с нуля»,
 *      block 1 paid) receives the versioned prompt, submits the short answer and
 *      gets teacher feedback back through the normal review path;
 *   2. an ineligible account (no payment, no lesson grant) cannot open or submit
 *      the same homework;
 *   3. the attempt stays tied to the exercise and rubric revisions the learner
 *      received, because both versions ride in the prompt text the learner sees.
 *
 * Nothing learner-identifying leaves this test: fixtures are synthetic.
 */
class JanuaryBeginnerGitaExerciseStagingTest extends TestCase
{
    use RefreshDatabase;

    private const EXERCISE_REVISION = 'h8812.1';

    private const RUBRIC_VERSION = 'h8812.rubric.v1';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    /** @test */
    public function eligible_january_learner_submits_versioned_exercise_and_receives_feedback(): void
    {
        [$teacher, $teacherUser] = $this->makeTeacher();
        [$course, $lesson] = $this->makeJanuaryLesson($teacher);

        $student = User::factory()->create();
        $this->payBlockOne($student, $course);

        // The learner's lesson page renders the versioned prompt through the real
        // delivery surface, not just the fixture the test authored.
        $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->assertSee('h8812.1', false)
            ->assertSee('h8812.rubric.v1', false)
            ->assertSee('dharmakṣetre', false);

        // The learner sees the exercise and rubric revisions in the prompt itself —
        // that is what ties the attempt to the version received (Q132).
        $prompt = $lesson->homework_prompt;
        $this->assertStringContainsString(self::EXERCISE_REVISION, $prompt);
        $this->assertStringContainsString(self::RUBRIC_VERSION, $prompt);
        $this->assertStringContainsString('dharmakṣetre', $prompt);
        $this->assertStringContainsString('धर्मक्षेत्रे', $prompt);

        // The beginner's short answer: locative singular of an a-stem neuter.
        $answer = 'dharmakṣetre — локатив (местный падеж) единственного числа, '
            .'основа на -a, средний род: dharmakṣetra n «поле дхармы»; '
            .'у kurukṣetre окончание -e то же самое по той же причине. '
            .'Источник: версия данных 0.1.0-dev, страница w/_44armakzetra.html.';

        $this->actingAs($student)->post(
            route('student.homework.store', [$course->slug, $lesson->id]),
            ['action' => 'submit', 'body' => $answer]
        )->assertRedirect();

        $submission = HomeworkSubmission::where('user_id', $student->id)
            ->where('lesson_id', $lesson->id)
            ->firstOrFail();
        $this->assertSame(HomeworkSubmission::STATUS_SUBMITTED, $submission->status);

        // Teacher returns individual feedback with reasoning (Q127) under the rubric.
        app(HomeworkService::class)->recordReview(
            $submission,
            $teacherUser,
            HomeworkSubmission::STATUS_NEEDS_REVISION,
            'C1–C4 верны. C5: укажите версию данных рядом со страницей слова. '
            .'Версия задания '.self::EXERCISE_REVISION.', рубрика '.self::RUBRIC_VERSION.'.'
        );

        $submission->refresh();
        $this->assertSame(HomeworkSubmission::STATUS_NEEDS_REVISION, $submission->status);
        $this->assertTrue(
            $submission->comments->contains(fn ($c) => str_contains((string) $c->body, 'C1–C4 верны')),
            'The learner must see the teacher feedback in the submission thread.'
        );
        Mail::assertQueued(HomeworkReviewedMail::class, fn ($m) => $m->hasTo($student->email));

        // Accepted attempt closes the loop; the review stays attached to the same submission.
        app(HomeworkService::class)->recordReview(
            $submission->fresh(),
            $teacherUser,
            HomeworkSubmission::STATUS_ACCEPTED,
            'Принято: цитата дополнена, разбор верен.'
        );
        $this->assertSame(HomeworkSubmission::STATUS_ACCEPTED, $submission->fresh()->status);
    }

    /** @test */
    public function ineligible_account_cannot_open_or_submit_the_same_homework(): void
    {
        [$teacher] = $this->makeTeacher();
        [$course, $lesson] = $this->makeJanuaryLesson($teacher);

        $outsider = User::factory()->create();

        $this->actingAs($outsider)->post(
            route('student.homework.store', [$course->slug, $lesson->id]),
            ['action' => 'submit', 'body' => 'попытка без доступа']
        )->assertForbidden();

        $this->assertDatabaseCount('homework_submissions', 0);
        $this->assertFalse(LessonAccessGrant::userCanWatch($outsider, $lesson));
    }

    /** @test */
    public function lesson_closed_for_homework_refuses_submission_even_for_a_paid_learner(): void
    {
        [$teacher] = $this->makeTeacher();
        [$course, $lesson] = $this->makeJanuaryLesson($teacher);
        // `homework_closed_at` is cast but not fillable — set it on the model directly.
        $lesson->homework_closed_at = now();
        $lesson->save();

        $student = User::factory()->create();
        $this->payBlockOne($student, $course);

        $this->actingAs($student)->post(
            route('student.homework.store', [$course->slug, $lesson->id]),
            ['action' => 'submit', 'body' => 'поздняя сдача']
        )->assertNotFound();

        $this->assertDatabaseCount('homework_submissions', 0);
    }

    /** @return array{0: Teacher, 1: User} */
    private function makeTeacher(): array
    {
        $teacher = Teacher::create(['name' => 'Толчельников И. Е.', 'email' => 'teacher@example.test']);
        $teacherUser = User::factory()->create(['role' => Roles::TEACHER, 'teacher_id' => $teacher->id]);

        return [$teacher, $teacherUser];
    }

    /** @return array{0: Course, 1: Lesson} */
    private function makeJanuaryLesson(Teacher $teacher): array
    {
        $course = Course::factory()->create([
            'teacher_id' => $teacher->id,
            'slug' => 'grammatika-gasuns-2026',
            'title' => 'Грамматика санскрита с нуля',
        ]);

        $prompt = <<<'PROMPT'
Бхагавадгита 1.1: धर्मक्षेत्रे कुरुक्षेत्रे समवेता युयुत्सवः ।
dharmakṣetre kurukṣetre samavetā yuyutsavaḥ |
Ответьте коротко: в каком падеже и числе стоит dharmakṣetre, к какому типу основы
и роду оно относится, дайте словарную форму dharmakṣetra и kurukṣetra с переводом
и укажите источник. Версия задания: h8812.1 · Рубрика: h8812.rubric.v1
PROMPT;

        $lesson = Lesson::factory()->for($course)->create([
            'title' => 'Задание 1: локатив единственного числа (БхГ 1.1)',
            'homework_enabled' => true,
            'homework_prompt' => $prompt,
            'is_free' => false,
            'block_number' => 1,
        ]);

        return [$course, $lesson];
    }

    private function payBlockOne(User $student, Course $course): void
    {
        Payment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'amount' => 8000,
            'tariff' => 'block_1',
            'status' => 'paid',
            'start_block' => 1,
            'end_block' => 1,
        ]);
    }
}
