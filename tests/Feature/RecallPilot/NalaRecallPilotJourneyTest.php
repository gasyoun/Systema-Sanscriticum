<?php

declare(strict_types=1);

namespace Tests\Feature\RecallPilot;

use App\Models\Course;
use App\Models\Payment;
use App\Models\RecallPrompt;
use App\Models\SrsCard;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Recall\RecallPilot;
use App\Services\Recall\RecallPilotReport;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * H8792 — the pilot's full loop against the REAL four-verse pack.
 *
 * One synthetic learner reads Nala XII.4–7, saves a word, cannot answer before
 * the boundary, returns exactly one week later, sees the sentence with the target
 * highlighted, submits a first answer, and RETRIES without overwriting it. One
 * teacher (the course's own teacher) scores the passage meaning. The report is
 * then read from the same service the teacher page renders.
 *
 * All users are factory-made. No live data, no messages, no course activation.
 */
class NalaRecallPilotJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const PACK_URL = '/dvaram/reading/kurs/nala-reading/nala-12-4-7';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();

        config([
            'cohort_courses.nala-reading.enabled' => true,
            'cohort_courses.nala-reading.course_slug' => 'nala-reading',
            'recall_pilot.courses' => ['nala-reading'],
            'recall_pilot.due_days' => 7,
        ]);
    }

    private function pilotCourse(): Course
    {
        return Course::factory()->create([
            'slug' => 'nala-reading',
            'title' => 'Сказание о Нале',
        ]);
    }

    private function entitledLearner(Course $course, string $name = 'Ученик Тестов'): User
    {
        $user = User::factory()->create(['name' => $name]);

        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 9990,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        return $user->fresh();
    }

    private function courseTeacher(Course $course): User
    {
        $teacher = Teacher::factory()->create();
        $course->forceFill(['teacher_id' => $teacher->id])->save();

        return User::factory()->create([
            'name' => 'Преподаватель Тестов',
            'role' => Roles::TEACHER,
            'teacher_id' => $teacher->id,
        ]);
    }

    /** @test */
    public function learner_reads_saves_returns_after_one_week_and_teacher_scores_the_first_answer(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00');
        $course = $this->pilotCourse();
        $learner = $this->entitledLearner($course);

        // 1. Read the real four-verse pack: Devanagari + analyzed tokens + save button.
        $this->actingAs($learner)->get(self::PACK_URL)
            ->assertOk()
            ->assertSee('Nala XII.4–7', false)
            ->assertSee('जम्ब्वाम्रलोध्र', false)
            ->assertSee('lodhra', false)
            ->assertSee('+ в колоду', false);

        // 2. Save one word. Card and prompt are written together.
        $this->actingAs($learner)
            ->post('/dvaram/reading/kurs/nala-reading/nala-12-4-7/srs', [
                'sentence' => 0,
                'token' => 2, // lodhra
            ])
            ->assertRedirect();

        $this->assertSame(1, SrsCard::query()->count());
        $prompt = RecallPrompt::query()->sole();
        $this->assertSame($learner->id, $prompt->user_id);
        $this->assertSame('lodhra', $prompt->target_form);
        $this->assertSame('loDra', $prompt->target_slp1);
        $this->assertSame('2026-12-03 09:00:00', $prompt->saved_at->toDateTimeString());
        $this->assertSame('2026-12-10 09:00:00', $prompt->due_at->toDateTimeString());

        // 3. Before the boundary the check is visible but not answerable: no form.
        $this->actingAs($learner)->get('/dvaram/reading/kurs/nala-reading/recall')
            ->assertOk()
            ->assertSee('Ждут своего срока')
            ->assertSee('10.12.2026')
            ->assertDontSee('Отправить первый ответ');

        $this->actingAs($learner)
            ->post("/dvaram/reading/kurs/nala-reading/recall/{$prompt->id}", [
                'answer' => 'слишком рано',
            ])
            ->assertRedirect()
            ->assertSessionHas('recall_status', RecallPilot::NOT_DUE);

        $this->assertNull($prompt->fresh()->first_answer);

        // 4. Exactly at the boundary (inclusive) the prompt opens, target marked.
        Carbon::setTestNow('2026-12-10 09:00:00');

        $response = $this->actingAs($learner)->get('/dvaram/reading/kurs/nala-reading/recall')
            ->assertOk()
            ->assertSee('Отправить первый ответ')
            ->assertSee('lodhra', false);

        $this->assertStringContainsString('data-recall-target', $response->getContent());
        $this->assertStringContainsString('<mark', $response->getContent());

        // 5. First answer is stored…
        $this->actingAs($learner)
            ->post("/dvaram/reading/kurs/nala-reading/recall/{$prompt->id}", [
                'answer' => 'здесь: дерево лодхра',
            ])
            ->assertRedirect()
            ->assertSessionHas('recall_status', RecallPilot::STORED);

        $prompt->refresh();
        $this->assertSame('здесь: дерево лодхра', $prompt->first_answer);
        $this->assertSame('2026-12-10 09:00:00', $prompt->first_answered_at->toDateTimeString());

        // The answered prompt leaves the «due» list; the form is gone, the answer stays.
        $this->actingAs($learner)->get('/dvaram/reading/kurs/nala-reading/recall')
            ->assertOk()
            ->assertSee('Сейчас проверок нет')
            ->assertSee('ждёт проверки')
            ->assertDontSee('Отправить первый ответ');

        // …and a retry reads it back instead of overwriting it.
        $this->actingAs($learner)
            ->post("/dvaram/reading/kurs/nala-reading/recall/{$prompt->id}", [
                'answer' => 'другое объяснение',
            ])
            ->assertRedirect()
            ->assertSessionHas('recall_status', RecallPilot::ALREADY_ANSWERED);

        $this->assertSame('здесь: дерево лодхра', $prompt->fresh()->first_answer);

        // 6. The course teacher sees the answer + the reference sense, and scores it.
        $teacher = $this->courseTeacher($course);

        $this->actingAs($teacher)->get('/dvaram/reading/kurs/nala-reading/recall/review')
            ->assertOk()
            ->assertSee('Базовая линия пилота')
            ->assertSee('Ученик Тестов')
            ->assertSee('здесь: дерево лодхра')
            ->assertSee('лодхра')
            ->assertSee('Зачесть смысл в контексте');

        $this->actingAs($teacher)
            ->post("/dvaram/reading/kurs/nala-reading/recall/{$prompt->id}/score", [
                'verdict' => RecallPrompt::SCORE_CORRECT,
            ])
            ->assertRedirect()
            ->assertSessionHas('recall_review_status', 'scored');

        $prompt->refresh();
        $this->assertSame(RecallPrompt::SCORE_CORRECT, $prompt->score);
        $this->assertSame($teacher->id, $prompt->scored_by);
        $this->assertNotNull($prompt->scored_at);

        // 7. The baseline report reads the same rows: 1/1, 1/1, 1/1.
        $report = app(RecallPilotReport::class)->forCourse('nala-reading');
        $byKey = collect($report['measures'])->keyBy('key');

        $this->assertSame(1, $byKey['saving']['numerator']);
        $this->assertSame(1, $byKey['saving']['denominator']);
        $this->assertSame(1, $byKey['return']['numerator']);
        $this->assertSame(1, $byKey['return']['denominator']);
        $this->assertSame(1, $byKey['recall']['numerator']);
        $this->assertSame(1, $byKey['recall']['denominator']);
        $this->assertSame(0, $report['unanswered']);

        $this->artisan('recall-pilot:report', ['course' => 'nala-reading'])
            ->expectsOutputToContain('Recall pilot — nala-reading')
            ->assertSuccessful();
    }

    /** @test */
    public function a_second_learner_cannot_read_or_answer_someone_elses_prompt(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00');
        $course = $this->pilotCourse();
        $owner = $this->entitledLearner($course, 'Владелец Слова');
        $other = $this->entitledLearner($course, 'Другой Ученик');

        $this->actingAs($owner)->post('/dvaram/reading/kurs/nala-reading/nala-12-4-7/srs', [
            'sentence' => 0,
            'token' => 2,
        ]);
        $prompt = RecallPrompt::query()->sole();

        Carbon::setTestNow('2026-12-10 09:00:00');

        // The other learner's own page is empty.
        $this->actingAs($other)->get('/dvaram/reading/kurs/nala-reading/recall')
            ->assertOk()
            ->assertDontSee('lodhra', false)
            ->assertSee('Сейчас проверок нет');

        // And a direct id is a 404, not a read.
        $this->actingAs($other)
            ->post("/dvaram/reading/kurs/nala-reading/recall/{$prompt->id}", ['answer' => 'чужое'])
            ->assertNotFound();

        $this->assertNull($prompt->fresh()->first_answer);

        // Learners never reach the teacher queue.
        $this->actingAs($other)
            ->get('/dvaram/reading/kurs/nala-reading/recall/review')
            ->assertForbidden();
    }

    /** @test */
    public function gates_fail_closed_for_guests_non_payers_disabled_course_and_unlisted_pilot(): void
    {
        $course = $this->pilotCourse();

        $this->get('/dvaram/reading/kurs/nala-reading/recall')->assertRedirect('/login');

        $nonPayer = User::factory()->create();
        $this->actingAs($nonPayer)->get('/dvaram/reading/kurs/nala-reading/recall')->assertNotFound();

        // A payer of a different course is not entitled here.
        $otherCourse = Course::factory()->create(['slug' => 'other-course']);
        $foreignPayer = User::factory()->create();
        Payment::create([
            'user_id' => $foreignPayer->id,
            'course_id' => $otherCourse->id,
            'amount' => 9990,
            'tariff' => 'full',
            'status' => 'paid',
        ]);
        $this->actingAs($foreignPayer)->get('/dvaram/reading/kurs/nala-reading/recall')->assertNotFound();

        // Deploy switch off → 404 even for a real payer.
        $payer = $this->entitledLearner($course);
        config(['cohort_courses.nala-reading.enabled' => false]);
        $this->actingAs($payer)->get('/dvaram/reading/kurs/nala-reading/recall')->assertNotFound();

        // Course enabled but recall pilot not listed → reader is read-only and recall 404s.
        config(['cohort_courses.nala-reading.enabled' => true]);
        config(['recall_pilot.courses' => []]);
        $this->actingAs($payer)->get(self::PACK_URL)
            ->assertOk()
            ->assertDontSee('+ в колоду', false);
        $this->actingAs($payer)->get('/dvaram/reading/kurs/nala-reading/recall')->assertNotFound();
    }

    /** @test */
    public function duplicate_word_save_creates_one_card_and_one_prompt(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00');
        $course = $this->pilotCourse();
        $learner = $this->entitledLearner($course);

        foreach ([1, 2] as $attempt) {
            $this->actingAs($learner)->post('/dvaram/reading/kurs/nala-reading/nala-12-4-7/srs', [
                'sentence' => 0,
                'token' => 2,
            ]);
        }

        $this->assertSame(1, SrsCard::query()->count());
        $this->assertSame(1, RecallPrompt::query()->count());
    }
}
