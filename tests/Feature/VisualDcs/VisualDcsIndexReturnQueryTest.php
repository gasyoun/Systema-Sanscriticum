<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\Course;
use App\Models\ExternalLearningProgress;
use App\Models\Payment;
use App\Models\User;
use App\Models\VisualDcsRelease;
use App\Models\VisualDcsUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class VisualDcsIndexReturnQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_browsing_a_preview_lemma_and_back_preserves_search_and_page(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        config([
            'features.visualdcs_verb' => true,
            'visualdcs.page_size' => 1,
            'visualdcs.preview_limit' => 5,
            'features.cabinet_hybrid' => false,
        ]);

        $release = VisualDcsRelease::create([
            'release_id' => 'visualdcs-navigation-fixture',
            'contract_version' => '1.0.0',
            'manifest_hash' => str_repeat('a', 64),
            'status' => VisualDcsRelease::STATUS_PROMOTED,
            'storage_path' => 'fixture/no-files-read',
            'promoted_at' => now(),
        ]);
        foreach ([
            ['fixture-bhu', 'bhū', 'bhavati'],
            ['fixture-gam-first', 'gam (первый)', 'gacchati'],
            ['fixture-gam-second', 'gam (второй)', 'gacchataḥ'],
        ] as $sort => [$id, $title, $form]) {
            VisualDcsUnit::create([
                'visualdcs_release_id' => $release->id,
                'surface' => 'verb',
                'unit_id' => $id,
                'tier' => 'full',
                'title' => $title,
                'title_lower' => mb_strtolower($title),
                'sort_order' => $sort,
                'summary' => [],
                'detail' => ['cells' => [['cellId' => 'fixture-cell', 'forms' => [$form]]]],
            ]);
        }

        $preview = $this->get(route('visualdcs.preview', 'verb'))->assertOk()
            ->assertSeeText('gam (второй)');
        $previewPage = new Crawler($preview->getContent());
        $this->assertCount(0, $previewPage->filter('a[href*="fixture-gam-second"]'));

        $this->actingAs(User::factory()->create());
        $original = route('student.visualdcs.index', ['surface' => 'verb', 'q' => 'gam', 'page' => 2, 'context' => 'fixture-only']);
        $result = $this->get($original)->assertOk()
            ->assertSeeText('gam (второй)')->assertDontSeeText('bhū')->assertDontSeeText('gam (первый)');
        $list = new Crawler($result->getContent());
        $detailsLink = $list->selectLink('gam (второй) full');
        $this->assertCount(1, $detailsLink);
        parse_str((string) parse_url($detailsLink->attr('href'), PHP_URL_QUERY), $detailState);
        ksort($detailState);
        $this->assertSame(['page' => '2', 'q' => 'gam'], $detailState);
        $detail = $this->get($detailsLink->attr('href'))->assertOk()
            ->assertSeeText('gacchataḥ')->assertDontSeeText('Отметить прогресс');
        $paradigm = new Crawler($detail->getContent());
        $returnLink = $paradigm->selectLink('← к списку');
        $this->assertCount(1, $returnLink);
        $returned = $this->get($returnLink->attr('href'))->assertOk();
        $returnedPage = new Crawler($returned->getContent());
        $this->assertSame('gam', $returnedPage->filter('#q')->attr('value'));
        parse_str((string) parse_url($returnLink->attr('href'), PHP_URL_QUERY), $backState);
        ksort($backState);
        $this->assertSame(['page' => '2', 'q' => 'gam'], $backState);
        $returned->assertSeeText('gam (второй)')->assertDontSeeText('bhū')->assertDontSeeText('gam (первый)');

        $direct = $this->get(route('student.visualdcs.show', ['surface' => 'verb', 'id' => 'fixture-bhu']))
            ->assertOk()->assertSeeText('bhavati');
        $directBack = (new Crawler($direct->getContent()))->selectLink('← к списку');
        $this->assertCount(1, $directBack);
        $this->assertSame(route('student.visualdcs.index', 'verb'), $directBack->attr('href'));

        $this->assertDatabaseCount((new ExternalLearningProgress)->getTable(), 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_saving_progress_preserves_filtered_page_and_distinct_root_id(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        config([
            'features.visualdcs_verb' => true,
            'visualdcs.page_size' => 1,
            'visualdcs.entitlement_course_slugs' => [],
            'features.cabinet_hybrid' => false,
        ]);

        $release = VisualDcsRelease::create([
            'release_id' => 'visualdcs-progress-navigation-fixture',
            'contract_version' => '1.0.0',
            'manifest_hash' => str_repeat('b', 64),
            'status' => VisualDcsRelease::STATUS_PROMOTED,
            'storage_path' => 'fixture/no-files-read',
            'promoted_at' => now(),
        ]);
        foreach ([['bhū', 'fixture-bhu'], ['abhikramay', 'first'], ['abhikrāmay', 'second']] as $sort => [$root, $form]) {
            VisualDcsUnit::create([
                'visualdcs_release_id' => $release->id, 'surface' => 'verb',
                'unit_id' => 'vdcs:v1:verb:'.$root, 'tier' => 'full',
                'title' => $root, 'title_lower' => mb_strtolower($root), 'sort_order' => $sort,
                'summary' => [], 'detail' => ['cells' => [['cellId' => 'fixture-cell', 'forms' => [$form]]]],
            ]);
        }

        $user = User::factory()->create();
        Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id, 'course_id' => Course::factory()->create()->id,
            'amount' => 1000, 'tariff' => 'full', 'status' => 'paid',
        ]));
        ExternalLearningProgress::create([
            'user_id' => $user->id, 'provider' => 'visualdcs', 'surface' => 'verb',
            'object_id' => 'vdcs:v1:verb:abhikramay', 'status' => 'completed', 'score' => 30, 'attempts' => 1,
        ]);

        $this->actingAs($user->fresh());
        $original = route('student.visualdcs.index', ['surface' => 'verb', 'q' => 'abhikr', 'page' => 2]);
        $list = new Crawler($this->get($original)->assertOk()->getContent());
        $detail = $list->selectLink('abhikrāmay full')->link()->getUri();
        $response = $this->get($detail)->assertOk()->assertSeeText('second')->assertSeeText('Отметить прогресс');
        $dom = new Crawler($response->getContent());

        $save = $dom->filter('form[action*="/progress"]')->attr('action');
        $this->from($detail)->post($save, ['status' => 'completed', 'score' => 80])->assertRedirect($detail);
        $saved = $this->get($detail)->assertOk()->assertSeeText('Прогресс сохранён.');
        $back = (new Crawler($saved->getContent()))->selectLink('← к списку')->link()->getUri();
        $this->assertSame($original, $back);

        $returned = $this->get($back)->assertOk()->assertSeeText('abhikrāmay')->assertDontSeeText('abhikramay');
        $this->assertSame('abhikr', (new Crawler($returned->getContent()))->filter('main input[name="q"]')->attr('value'));
        $this->assertDatabaseHas('external_learning_progress', [
            'user_id' => $user->id, 'object_id' => 'vdcs:v1:verb:abhikrāmay', 'status' => 'completed', 'score' => 80,
        ]);
        $this->assertDatabaseHas('external_learning_progress', [
            'user_id' => $user->id, 'object_id' => 'vdcs:v1:verb:abhikramay', 'status' => 'completed', 'score' => 30, 'attempts' => 1,
        ]);

        // Opening a detail without a list context must not acquire query parameters.
        $direct = route('student.visualdcs.show', ['surface' => 'verb', 'id' => rawurlencode('vdcs:v1:verb:bhū')]);
        $directPage = new Crawler($this->get($direct)->assertOk()->getContent());
        $directSave = $directPage->filter('form[action*="/progress"]')->attr('action');
        $this->assertNull(parse_url($directSave, PHP_URL_QUERY));
        $this->post($directSave, ['status' => 'completed'])->assertRedirect($direct);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
