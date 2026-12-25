<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SurveyResponse;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SurveyOptionalScaleRoundTripTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        config(['surveys.enabled' => true]);
    }

    public function test_unanswered_scales_are_distinct_from_an_explicit_zero_in_the_form_and_export(): void
    {
        $slug = 'post3m';
        $this->assertFalse(config("surveys.definitions.$slug.reward_enabled"));
        $url = route('survey.show', $slug);
        $store = route('survey.store', $slug);
        $done = route('survey.show', ['slug' => $slug, 'done' => 1]);

        $page = new Crawler($this->get($url)->assertOk()->getContent());
        $form = $page->selectButton('Отправить ответы')->form([
            'want_next' => 'Пока ничего',
            'liked' => 'Выдуманный учебный ответ',
        ]);
        $values = $form->getPhpValues();
        $this->post($store, $values)->assertRedirect($done);
        $skipped = SurveyResponse::query()->sole();
        $this->assertSame([
            'liked' => 'Выдуманный учебный ответ',
            'want_next' => 'Пока ничего',
        ], $skipped->answers);
        $this->assertCount(0, $page->filter('input[name="nps"][checked]'));
        $this->assertArrayNotHasKey('nps', $values);

        // A genuine zero selection survives correction of another form error.
        $this->from($url)->post($store, ['nps' => '0'])
            ->assertRedirect($url)
            ->assertSessionHasErrors('want_next');
        $this->assertDatabaseCount('survey_responses', 1);
        $page = new Crawler($this->get($url)->assertOk()->getContent());
        $this->assertCount(1, $page->filter('input[name="nps"][value="0"][checked]'));
        $this->assertCount(0, $page->filter('input[name="subscription_interest"][checked]'));
        $form = $page->selectButton('Отправить ответы')->form([
            'want_next' => 'Пока ничего',
            'subscription_interest' => '5',
        ]);
        $this->post($store, $form->getPhpValues())->assertRedirect($done);
        $responses = SurveyResponse::query()->orderBy('id')->get();
        $this->assertCount(2, $responses);
        $this->assertSame(0, $responses[1]->answers['nps']);
        $this->assertSame(5, $responses[1]->answers['subscription_interest']);
        foreach ($responses as $response) {
            $this->assertNull($response->reward_choice);
            $this->assertNull($response->contact);
        }

        $csv = $this->actingAs(User::factory()->create(['role' => Roles::ADMIN]))
            ->get(route('survey.export', $slug))->assertOk()->streamedContent();
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, substr($csv, 3)); // UTF-8 BOM
        rewind($stream);
        $header = fgetcsv($stream, 0, ';', '"', '');
        $first = fgetcsv($stream, 0, ';', '"', '');
        $second = fgetcsv($stream, 0, ';', '"', '');
        fclose($stream);

        $questions = collect(config("surveys.definitions.$slug.questions"))->keyBy('id');
        $npsColumn = array_search($questions['nps']['label'], $header, true);
        $interestColumn = array_search($questions['subscription_interest']['label'], $header, true);
        $this->assertNotFalse($npsColumn);
        $this->assertNotFalse($interestColumn);
        $this->assertSame('', $first[$npsColumn]);
        $this->assertSame('', $first[$interestColumn]);
        $this->assertSame('0', $second[$npsColumn]);
        $this->assertSame('5', $second[$interestColumn]);

        $this->travelTo(now());
        $dir = storage_path('app/survey-tabulation/'.$slug.'-'.now()->format('Ymd-Hi'));
        $this->assertDirectoryDoesNotExist($dir);
        try {
            $this->artisan('survey:tabulate', ['slug' => $slug, '--json' => true])->assertSuccessful();
            $report = json_decode((string) file_get_contents($dir.'/tabulation.json'), true);
            $closed = collect($report['closed'])->keyBy('question_id');
            $this->assertSame(1, $closed['nps']['answered']);
            $this->assertSame(1, $closed['nps']['distribution'][0]);
            $this->assertSame(1, $closed['subscription_interest']['answered']);
            $this->assertSame(1, $closed['subscription_interest']['distribution'][5]);
        } finally {
            File::deleteDirectory($dir);
            $this->travelBack();
        }
    }

    public function test_required_scale_and_range_validation_still_allow_an_explicit_zero(): void
    {
        $slug = 'synthetic-scale-roundtrip';
        config(["surveys.definitions.$slug" => [
            'title' => 'Учебная фикстура',
            'intro' => 'Синтетическая одноразовая анкета',
            'reward_enabled' => false,
            'questions' => [
                ['id' => 'score', 'type' => 'scale', 'min' => 0, 'max' => 3, 'required' => true, 'label' => 'Результат'],
                ['id' => 'optional', 'type' => 'scale', 'min' => 1, 'max' => 5, 'label' => 'Дополнительная оценка'],
            ],
        ]]);
        $url = route('survey.show', $slug);
        $store = route('survey.store', $slug);
        $page = new Crawler($this->get($url)->assertOk()->getContent());
        $this->assertCount(4, $page->filter('input[name="score"][required]'));
        $this->assertCount(0, $page->filter('input[name="score"][checked]'));

        $this->from($url)->post($store, [])->assertSessionHasErrors('score');
        $this->from($url)->post($store, ['score' => '4'])->assertSessionHasErrors('score');
        $this->from($url)->post($store, ['score' => '0', 'optional' => '0'])->assertSessionHasErrors('optional');
        $this->assertDatabaseCount('survey_responses', 0);

        $this->post($store, ['score' => '0'])->assertRedirect(route('survey.show', ['slug' => $slug, 'done' => 1]));
        $this->assertSame(['score' => 0], SurveyResponse::query()->sole()->answers);
    }
}
