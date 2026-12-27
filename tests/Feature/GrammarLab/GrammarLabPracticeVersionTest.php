<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarAttempt;
use App\Models\GrammarExercise;
use App\Models\GrammarLabEntitlement;
use App\Models\GrammarMastery;
use App\Services\GrammarLab\ExercisePublisher;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;

final class GrammarLabPracticeVersionTest extends GrammarLabTestCase
{
    public function test_republished_exercise_does_not_grade_an_old_form_against_new_content(): void
    {
        $this->enableLab();
        Http::preventStrayRequests();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create(['user_id' => $student->id, 'grant_kind' => 'pilot']);
        $this->actingAs($student);

        $url = route('student.grammar-lab.practice', 'ablaut-grades');
        $attemptUrl = route('student.grammar-lab.attempt', 'ablaut-grades');
        $publisher = app(ExercisePublisher::class);
        $old = GrammarExercise::query()->where('exercise_id', 'ex:grammar-lab:ablaut-grades')->sole();

        $otherPayload = $old->payload;
        $otherPayload['id'] = 'ex:grammar-lab:fixture-other-topic';
        $otherPayload['topic_id'] = 'subject:grammar-lab:set-anit-vet';
        $otherPayload['prompt_ru'] = 'Синтетическое упражнение другой темы (версия 1).';
        $publisher->ingest($otherPayload);

        $oldPage = new Crawler($this->get($url)->assertOk()->getContent());
        $form = [
            'exercise_id' => $old->exercise_id,
            'content_hash' => $old->content_hash,
            'answer' => $oldPage->filter('input[name="answer"][value="guṇa"]')->attr('value'),
        ];

        // Another topic changing must not invalidate this topic's form.
        $otherPayload['prompt_ru'] = 'Синтетическое упражнение другой темы (версия 2).';
        $publisher->ingest($otherPayload);
        $this->post($attemptUrl, $form)->assertOk()
            ->assertViewHas('result', ['correct' => true, 'given' => 'guṇa']);

        $updated = $old->payload;
        $updated['prompt_ru'] = 'Синтетическое упражнение версии 2: выберите vṛddhi.';
        $updated['answer'] = $updated['answer_normalized'] = 'vṛddhi';
        $updated['choices'] = ['нулевая', 'guṇa', 'vṛddhi'];
        $updated['distractors'] = ['нулевая', 'guṇa'];
        $new = $publisher->ingest($updated);
        $this->assertSame(GrammarExercise::STATUS_PUBLISHED, $new->status);
        $this->assertNotSame($form['content_hash'], $new->content_hash);

        $this->from($url)->post($attemptUrl, $form)
            ->assertRedirect($url)
            ->assertSessionHasErrors(['answer' => 'Упражнение обновилось. Выберите ответ в новой версии.']);
        $this->assertDatabaseCount('grammar_attempts', 1);
        $mastery = GrammarMastery::query()->where('user_id', $student->id)->sole();
        $this->assertSame(1, (int) $mastery->attempt_count);
        $this->assertSame(1, (int) $mastery->correct_count);
        $this->assertSame(1, (int) $mastery->correct_streak);

        // Verify the ordinary browser carries the actual snapshot, including
        // one from the newly rendered question after the redirect.
        $this->assertSame($form['exercise_id'], $oldPage->filter('input[name="exercise_id"]')->attr('value'));
        $this->assertSame($form['content_hash'], $oldPage->filter('input[name="content_hash"]')->attr('value'));
        $page = $this->get($url)->assertOk()
            ->assertSeeText('Упражнение обновилось. Выберите ответ в новой версии.')
            ->assertSeeText($updated['prompt_ru']);
        $fresh = new Crawler($page->getContent());
        $snapshot = [
            'exercise_id' => $fresh->filter('input[name="exercise_id"]')->attr('value'),
            'content_hash' => $fresh->filter('input[name="content_hash"]')->attr('value'),
        ];
        $this->assertSame($new->content_hash, $snapshot['content_hash']);

        $this->post($attemptUrl, $snapshot + ['answer' => 'guṇa'])->assertOk()
            ->assertViewHas('result', ['correct' => false, 'given' => 'guṇa']);
        $this->post($attemptUrl, $snapshot + ['answer' => 'vṛddhi'])->assertOk()
            ->assertViewHas('result', ['correct' => true, 'given' => 'vṛddhi']);
        $this->assertSame([
            [$form['content_hash'], true],
            [$snapshot['content_hash'], false],
            [$snapshot['content_hash'], true],
        ], GrammarAttempt::query()->where('user_id', $student->id)->orderBy('id')->get()
            ->map(fn (GrammarAttempt $attempt): array => [$attempt->content_hash, (bool) $attempt->correct])->all());
    }
}
