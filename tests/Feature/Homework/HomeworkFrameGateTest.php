<?php

declare(strict_types=1);

namespace Tests\Feature\Homework;

use App\Models\Course;
use App\Models\HomeworkComment;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Z8N: каркасный гейт сдачи ДЗ (пилот op.sandhi_split).
 *
 * Гейт обязан молчать по умолчанию и вне сандхи-заданий: он не оценивает,
 * а только требует показать деление, правило и проверку.
 */
class HomeworkFrameGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
    }

    /** @test */
    public function sandhi_submission_without_frame_fields_is_refused_when_flag_is_on(): void
    {
        config(['features.homework_frame_gate' => true]);
        [$course, $lesson] = $this->lessonWithPrompt('Разложите сандхи: rāmeśvaraḥ');
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Моё решение',
            ])
            ->assertSessionHasErrors(['split', 'rule', 'check']);

        $this->assertNull(HomeworkSubmission::where('user_id', $student->id)->first(),
            'Работа без показа ходов не должна сохраняться как сдача.');
    }

    /** @test */
    public function sandhi_submission_with_frame_fields_records_the_block(): void
    {
        config(['features.homework_frame_gate' => true]);
        [$course, $lesson] = $this->lessonWithPrompt('Разложите сандхи: rāmeśvaraḥ');
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Моё решение',
                'split' => 'rāma + īśvaraḥ',
                'rule' => 'a + ī → e',
                'check' => 'rāmeśvaraḥ в словаре как имя храма Рамы',
            ])
            ->assertSessionHasNoErrors();

        $submission = HomeworkSubmission::where('user_id', $student->id)->first();
        $this->assertNotNull($submission);

        $body = (string) HomeworkComment::where('submission_id', $submission->id)
            ->orderByDesc('id')->value('body');
        $this->assertStringContainsString('[каркас: op.sandhi_split]', $body);
        $this->assertStringContainsString('Снятие сандхи: rāma + īśvaraḥ', $body);
        $this->assertStringContainsString('Правило стыка: a + ī → e', $body);
        $this->assertStringContainsString('Проверка:', $body);
    }

    /** @test */
    public function flag_off_keeps_the_form_unchanged(): void
    {
        config(['features.homework_frame_gate' => false]);
        [$course, $lesson] = $this->lessonWithPrompt('Разложите сандхи: rāmeśvaraḥ');
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Моё решение',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(HomeworkSubmission::where('user_id', $student->id)->first());
    }

    /** @test */
    public function non_sandhi_prompt_is_not_gated_even_with_flag_on(): void
    {
        config(['features.homework_frame_gate' => true]);
        [$course, $lesson] = $this->lessonWithPrompt('Сделайте упражнение на склонение');
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Моё решение',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(HomeworkSubmission::where('user_id', $student->id)->first());
    }

    /** @test */
    public function draft_is_never_gated(): void
    {
        config(['features.homework_frame_gate' => true]);
        [$course, $lesson] = $this->lessonWithPrompt('Разложите сандхи: rāmeśvaraḥ');
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'draft',
                'body' => 'Черновик без полей',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(HomeworkSubmission::where('user_id', $student->id)->first());
    }

    /** @test */
    public function sandhi_lesson_page_shows_frame_fields_when_flag_is_on(): void
    {
        config(['features.homework_frame_gate' => true]);
        [$course, $lesson] = $this->lessonWithPrompt('Разложите сандхи: rāmeśvaraḥ');
        $student = User::factory()->create();

        $html = $this->actingAs($student)
            ->get(route('student.lesson', [$course->slug, $lesson->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-testid="homework-frame-fields"', $html);
        $this->assertStringContainsString('name="split"', $html);
        $this->assertStringContainsString('name="rule"', $html);
        $this->assertStringContainsString('name="check"', $html);
    }

    /** @test */
    public function operation_marker_gates_even_without_sandhi_words(): void
    {
        config(['features.homework_frame_gate' => true]);
        [$course, $lesson] = $this->lessonWithPrompt('Выполните упражнение',
            ['homework_operation' => 'op.sandhi_split']);
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Моё решение',
            ])
            ->assertSessionHasErrors(['split', 'rule', 'check']);
    }

    /** @test */
    public function operation_marker_of_another_operation_disables_the_gate(): void
    {
        config(['features.homework_frame_gate' => true]);
        [$course, $lesson] = $this->lessonWithPrompt('Разложите сандхи: rāmeśvaraḥ',
            ['homework_operation' => 'op.translate_learning']);
        $student = User::factory()->create();

        $this->actingAs($student)
            ->post(route('student.homework.store', [$course->slug, $lesson->id]), [
                'action' => 'submit',
                'body' => 'Моё решение',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(HomeworkSubmission::where('user_id', $student->id)->first());
    }

    /** @return array{0: Course, 1: Lesson} */
    private function lessonWithPrompt(string $prompt, array $extra = []): array
    {
        $course = Course::factory()->create(['slug' => 'grammatika-frame-gate-'.uniqid()]);
        $lesson = Lesson::factory()->for($course)->create(array_merge([
            'homework_enabled' => true,
            'homework_prompt' => $prompt,
            'is_free' => true,
            'block_number' => 2,
        ], $extra));

        return [$course, $lesson];
    }
}
