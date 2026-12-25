<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\CabinetMasteryQuiz;
use App\Models\CabinetMasteryAttempt;
use App\Models\User;
use App\Support\CabinetMastery;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CabinetMasteryTest extends TestCase
{
    use RefreshDatabase;

    public function test_curator_bank_every_correct_key_exists_and_ids_are_unique(): void
    {
        $this->assertBankSound(CabinetMastery::AUDIENCE_CURATOR);
        $this->assertBankSound(CabinetMastery::AUDIENCE_STUDENT);
        $this->assertBankSound(CabinetMastery::AUDIENCE_TEACHER);
        $this->assertBankSound(CabinetMastery::AUDIENCE_ACCOUNTANT);
    }

    public function test_all_correct_answers_pass(): void
    {
        foreach ([
            CabinetMastery::AUDIENCE_CURATOR,
            CabinetMastery::AUDIENCE_STUDENT,
            CabinetMastery::AUDIENCE_TEACHER,
            CabinetMastery::AUDIENCE_ACCOUNTANT,
        ] as $audience) {
            $bank = CabinetMastery::bank($audience);
            $answers = [];
            foreach ($bank['questions'] as $question) {
                $answers[$question['id']] = $question['correct'];
            }
            $graded = CabinetMastery::grade($audience, $answers);
            $this->assertTrue($graded['passed'], $audience);
            $this->assertSame($graded['total'], $graded['score'], $audience);
        }
    }

    public function test_empty_answers_fail(): void
    {
        $graded = CabinetMastery::grade(CabinetMastery::AUDIENCE_CURATOR, []);
        $this->assertFalse($graded['passed']);
        $this->assertSame(0, $graded['score']);
    }

    public function test_shuffle_is_a_permutation_and_not_always_first_correct(): void
    {
        $userId = 42;
        $firstIsCorrect = 0;
        $questions = CabinetMastery::questionsForDisplay(CabinetMastery::AUDIENCE_CURATOR, $userId);

        foreach ($questions as $question) {
            $keys = array_keys($question['options']);
            $original = CabinetMastery::bank(CabinetMastery::AUDIENCE_CURATOR)['questions'];
            $source = collect($original)->firstWhere('id', $question['id']);
            $this->assertSameCanonicalOptions($source['options'], $question['options']);
            if (($keys[0] ?? null) === $question['correct']) {
                $firstIsCorrect++;
            }
        }

        $this->assertLessThan(count($questions), $firstIsCorrect, 'все правильные ответы стоят первыми — тест ничего не меряет');
    }

    public function test_curator_page_is_open_to_a_manager_and_closed_to_a_teacher(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $this->actingAs($manager);
        $this->assertTrue(CabinetMasteryQuiz::canAccess());
        $this->get(CabinetMasteryQuiz::getUrl())->assertOk()->assertSee('Проверка овладения кабинетом', false);

        $teacher = User::factory()->create(['role' => Roles::TEACHER]);
        $this->actingAs($teacher);
        $this->assertFalse(CabinetMasteryQuiz::canAccess());
        $this->get(CabinetMasteryQuiz::getUrl())->assertForbidden();
    }

    public function test_curator_page_is_closed_to_an_accountant(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $accountant = User::factory()->create(['role' => Roles::ACCOUNTANT]);
        $this->actingAs($accountant);
        $this->assertFalse(CabinetMasteryQuiz::canAccess());
        $this->get(CabinetMasteryQuiz::getUrl())->assertForbidden();
    }

    public function test_curator_submit_stores_a_passing_attempt(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $manager = User::factory()->create(['role' => Roles::MANAGER]);
        $this->actingAs($manager);

        $answers = [];
        foreach (CabinetMastery::bank(CabinetMastery::AUDIENCE_CURATOR)['questions'] as $question) {
            $answers[$question['id']] = $question['correct'];
        }

        Livewire::test(CabinetMasteryQuiz::class)
            ->set('answers', $answers)
            ->call('submit')
            ->assertHasNoErrors();

        $row = CabinetMasteryAttempt::query()->where('user_id', $manager->id)->first();
        $this->assertNotNull($row);
        $this->assertTrue($row->passed);
        $this->assertSame(CabinetMastery::AUDIENCE_CURATOR, $row->audience);
        $this->assertSame(10, $row->score);
    }

    public function test_student_page_requires_login_and_records_an_attempt(): void
    {
        $this->get(route('student.cabinet-mastery'))->assertRedirect();

        $student = User::factory()->create();
        $this->actingAs($student)
            ->get(route('student.cabinet-mastery'))
            ->assertOk()
            ->assertSee('Проверка: что умею в кабинете', false);

        $answers = [];
        foreach (CabinetMastery::bank(CabinetMastery::AUDIENCE_STUDENT)['questions'] as $question) {
            $answers[$question['id']] = $question['correct'];
        }

        $response = $this->actingAs($student)
            ->post(route('student.cabinet-mastery.submit'), ['answers' => $answers])
            ->assertStatus(303);

        $row = CabinetMasteryAttempt::query()->where('user_id', $student->id)->first();
        $this->assertNotNull($row);
        $this->assertTrue($row->passed);
        $this->assertSame(CabinetMastery::AUDIENCE_STUDENT, $row->audience);
        $resultUrl = route('student.cabinet-mastery', ['attempt' => $row->id]);
        $response->assertRedirect($resultUrl);
        $this->get($resultUrl)->assertOk()->assertSeeText('зачет');
        $this->get($resultUrl)->assertOk()->assertSeeText('зачет');
        $this->assertDatabaseCount('cabinet_mastery_attempts', 1);
    }

    public function test_student_can_review_a_failed_attempt_and_explicitly_try_again(): void
    {
        $student = User::factory()->create();
        $url = route('student.cabinet-mastery');
        $page = new Crawler($this->actingAs($student)->get($url)->assertOk()->getContent());
        $form = $page->selectButton('Проверить')->form();
        $questions = CabinetMastery::questionsForDisplay(CabinetMastery::AUDIENCE_STUDENT, (int) $student->id);
        $answers = [];
        foreach ($questions as $question) {
            $answer = collect(array_keys($question['options']))->first(fn ($key) => $key !== $question['correct']);
            $answers[$question['id']] = $answer;
            $form->setValues(['answers['.$question['id'].']' => $answer]);
        }

        $response = $this->from($url)->post($form->getUri(), $form->getPhpValues())->assertStatus(303);
        $attempt = CabinetMasteryAttempt::query()->sole();
        $this->assertFalse($attempt->passed);
        $resultUrl = route('student.cabinet-mastery', ['attempt' => $attempt->id]);
        $response->assertRedirect($resultUrl);

        $page = new Crawler($this->get($resultUrl)->assertOk()->assertSeeText('Не то.')->getContent());
        $questionsRegion = $page->filter('#cabinet-mastery-questions');
        $this->assertCount(count($questions), $questionsRegion->filter('fieldset[disabled]'));
        $this->assertCount(0, $questionsRegion->filter('button[type="submit"]'));
        foreach ($answers as $id => $answer) {
            $this->assertSame($answer, $questionsRegion->filter('input[name="answers['.$id.']"][checked]')->attr('value'));
        }
        $this->get($resultUrl)->assertOk();
        $this->assertDatabaseCount('cabinet_mastery_attempts', 1);

        $fresh = $page->selectLink('Пройти заново')->link()->getUri();
        $newPage = new Crawler($this->get($fresh)->assertOk()->getContent());
        $this->assertCount(0, $newPage->filter('#cabinet-mastery-questions input[checked]'));
        $newForm = $newPage->selectButton('Проверить')->form();
        foreach ($questions as $question) {
            $newForm->setValues(['answers['.$question['id'].']' => $question['correct']]);
        }
        $this->from($url)->post($newForm->getUri(), $newForm->getPhpValues())->assertStatus(303);
        $this->assertDatabaseCount('cabinet_mastery_attempts', 2);
        // The earlier result URL still shows that attempt, not the latest attempt.
        $this->get($resultUrl)->assertOk()->assertSeeText('0 из '.count($questions))->assertSeeText('Результат сохранён.');
    }

    public function test_student_can_only_reopen_own_student_attempt_and_sees_its_saved_score(): void
    {
        $student = User::factory()->create();
        $other = User::factory()->create();
        $attributes = ['audience' => CabinetMastery::AUDIENCE_STUDENT, 'score' => 4, 'total' => 5, 'passed' => true, 'answers' => []];
        $older = CabinetMasteryAttempt::create(['user_id' => $student->id] + $attributes);
        $foreign = CabinetMasteryAttempt::create(['user_id' => $other->id] + $attributes);
        $otherAudience = CabinetMasteryAttempt::create([
            'user_id' => $student->id,
            'audience' => CabinetMastery::AUDIENCE_CURATOR,
        ] + $attributes);

        $resultUrl = route('student.cabinet-mastery', ['attempt' => $older->id]);
        $this->actingAs($student)->get($resultUrl)
            ->assertOk()
            ->assertSeeText('4 из 5')
            ->assertSeeText('зачет.')
            ->assertSeeText('Результат сохранён.')
            ->assertDontSee('name="answers[', false);
        foreach ([$foreign, $otherAudience] as $attempt) {
            $this->get(route('student.cabinet-mastery', ['attempt' => $attempt->id]))->assertNotFound();
        }
        $this->assertDatabaseCount('cabinet_mastery_attempts', 3);
    }

    public function test_student_get_after_validation_preserves_only_previously_selected_answers(): void
    {
        $student = User::factory()->create();
        $questions = CabinetMastery::questionsForDisplay(CabinetMastery::AUDIENCE_STUDENT, (int) $student->id);
        $selected = [
            $questions[0]['id'] => array_key_first($questions[0]['options']),
            $questions[1]['id'] => array_key_last($questions[1]['options']),
        ];
        $errors = new ViewErrorBag;
        $errors->put('default', new MessageBag([
            'answers.'.$questions[2]['id'] => 'Отметьте вариант.',
        ]));

        $response = $this->actingAs($student)
            ->withSession(['_old_input' => ['answers' => $selected], 'errors' => $errors])
            ->get(route('student.cabinet-mastery'))
            ->assertOk()
            ->assertSee('Отметьте вариант.');
        $page = new Crawler($response->getContent());
        $this->assertCount(32, $page->filter('input[type="radio"][required]'));
        $errorId = 'mastery-error-'.$questions[2]['id'];
        $fieldset = $page->filter('fieldset[aria-describedby="'.$errorId.'"]');
        $this->assertCount(1, $fieldset);
        $this->assertCount(4, $fieldset->filter('input[type="radio"][aria-invalid="true"]'));
        $this->assertCount(1, $page->filter('[id="'.$errorId.'"]'));
        $this->assertSame('Отметьте вариант.', $page->filter('[id="'.$errorId.'"]')->text());
        $checked = $page->filter('input[type="radio"][checked]');
        $this->assertCount(2, $checked);
        foreach ($selected as $id => $answer) {
            $radio = $page->filter('input[name="answers['.$id.']"][checked]');
            $this->assertCount(1, $radio);
            $this->assertSame($answer, $radio->attr('value'));
        }
        $this->assertCount(0, $page->filter('input[name="answers['.$questions[2]['id'].']"][checked]'));
        $this->assertDatabaseCount('cabinet_mastery_attempts', 0);
    }

    public function test_dashboard_links_to_the_student_quiz(): void
    {
        $student = User::factory()->create();
        $this->actingAs($student)
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee(route('student.cabinet-mastery'), false);
    }

    /**
     * @param  array<string, string>  $a
     * @param  array<string, string>  $b
     */
    private function assertSameCanonicalOptions(array $a, array $b): void
    {
        ksort($a);
        $copy = $b;
        ksort($copy);
        $this->assertSame($a, $copy);
    }

    private function assertBankSound(string $audience): void
    {
        $bank = CabinetMastery::bank($audience);
        $ids = [];
        foreach ($bank['questions'] as $question) {
            $this->assertArrayHasKey('id', $question);
            $this->assertArrayHasKey('correct', $question);
            $this->assertArrayHasKey($question['correct'], $question['options']);
            $ids[] = $question['id'];
        }
        $this->assertSame($ids, array_unique($ids));
        $this->assertGreaterThan(0, $bank['pass']);
        $this->assertLessThanOrEqual(count($bank['questions']), $bank['pass']);
    }
}
