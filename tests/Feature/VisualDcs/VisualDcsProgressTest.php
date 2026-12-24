<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\ActivityEvent;
use App\Models\Course;
use App\Models\ExternalLearningProgress;
use App\Models\Payment;
use App\Models\User;
use App\Services\Learning\ExternalLearningProgressService;
use App\Services\Learning\VisualDcsReleaseImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class VisualDcsProgressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        config(['features.visualdcs_verb' => true]);
        app(VisualDcsReleaseImporter::class)->import(base_path('tests/fixtures/visualdcs/complete'));
    }

    private function paidUser(): User
    {
        $course = Course::factory()->create();
        $user = User::factory()->create();
        Payment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'amount' => 10000,
            'tariff' => 'full',
            'status' => 'paid',
        ]);

        return $user->fresh();
    }

    public function test_upsert_is_idempotent_and_increments_attempts(): void
    {
        $user = $this->paidUser();
        $svc = app(ExternalLearningProgressService::class);

        $first = $svc->upsert($user, 'vdcs:v1:verb:ah', ExternalLearningProgress::STATUS_STARTED);
        $second = $svc->upsert($user, 'vdcs:v1:verb:ah', ExternalLearningProgress::STATUS_STARTED);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(2, $second->attempts);
        $this->assertSame(1, ExternalLearningProgress::query()->count());
    }

    public function test_second_device_resumes_same_row(): void
    {
        $user = $this->paidUser();
        $svc = app(ExternalLearningProgressService::class);
        $svc->upsert($user, 'vdcs:v1:verb:ah', ExternalLearningProgress::STATUS_STARTED, null, ['device' => 'desktop']);
        $svc->upsert($user, 'vdcs:v1:verb:ah', ExternalLearningProgress::STATUS_COMPLETED, 80, ['device' => 'phone']);

        $row = ExternalLearningProgress::query()->sole();
        $this->assertSame(ExternalLearningProgress::STATUS_COMPLETED, $row->status);
        $this->assertSame(80, $row->score);
        $this->assertSame(2, $row->attempts);
        $this->assertNotNull($row->completed_at);
    }

    public function test_unknown_object_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);
        app(ExternalLearningProgressService::class)->upsert(
            $this->paidUser(),
            'vdcs:v1:verb:not-a-root',
            ExternalLearningProgress::STATUS_STARTED,
        );
    }

    public function test_activity_events_cover_projection(): void
    {
        $user = $this->paidUser();
        $svc = app(ExternalLearningProgressService::class);
        $svc->upsert($user, 'vdcs:v1:verb:ah', ExternalLearningProgress::STATUS_STARTED);
        $svc->upsert($user, 'vdcs:v1:verb:ah', ExternalLearningProgress::STATUS_COMPLETED);

        $this->assertTrue($svc->countsReconcile($user));
        $this->assertGreaterThanOrEqual(2, ActivityEvent::query()->where('user_id', $user->id)->count());
    }

    public function test_form_post_saves_progress(): void
    {
        $user = $this->paidUser();

        $this->actingAs($user)
            ->post('/dvaram/visualdcs/verb/'.rawurlencode('vdcs:v1:verb:ah').'/progress', [
                'status' => 'completed',
                'score' => 70,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('external_learning_progress', [
            'user_id' => $user->id,
            'object_id' => 'vdcs:v1:verb:ah',
            'status' => 'completed',
            'score' => 70,
        ]);
    }

    public function test_validation_rerender_preserves_input_and_links_field_errors(): void
    {
        $user = $this->paidUser();
        app(ExternalLearningProgressService::class)->upsert($user, 'vdcs:v1:verb:ah', ExternalLearningProgress::STATUS_COMPLETED, 70);
        $url = '/dvaram/visualdcs/verb/'.rawurlencode('vdcs:v1:verb:ah');
        $errors = new ViewErrorBag;
        $errors->put('default', new MessageBag(['score' => 'Оценка должна быть не больше 100.']));
        $html = $this->actingAs($user)
            ->withSession(['_old_input' => ['status' => 'mastered', 'score' => '101'], 'errors' => $errors])
            ->get($url)->assertOk()->getContent();
        $page = new Crawler($html);
        $this->assertSame('mastered', $page->filter('input[name="status"][checked]')->attr('value'));
        $score = $page->filter('input[name="score"]');
        $this->assertSame('101', $score->attr('value'));
        $this->assertSame('true', $score->attr('aria-invalid'));
        $this->assertSame('Оценка должна быть не больше 100.', $page->filter('#'.$score->attr('aria-describedby').'[role="alert"]')->text());
        $this->assertDatabaseHas('external_learning_progress', ['user_id' => $user->id, 'object_id' => 'vdcs:v1:verb:ah', 'status' => 'completed', 'score' => 70]);

        $fresh = new Crawler($this->withSession(['_old_input' => [], 'errors' => new ViewErrorBag])->get($url)->assertOk()->getContent());
        $this->assertSame('completed', $fresh->filter('input[name="status"][checked]')->attr('value'));
        $this->assertSame('70', $fresh->filter('input[name="score"]')->attr('value'));
        $this->assertNull($fresh->filter('input[name="score"]')->attr('aria-invalid'));
    }

    public function test_status_validation_error_is_associated_with_its_group(): void
    {
        $user = $this->paidUser();
        $errors = new ViewErrorBag;
        $errors->put('default', new MessageBag(['status' => 'Выберите допустимый статус.']));
        $url = '/dvaram/visualdcs/verb/'.rawurlencode('vdcs:v1:verb:ah');
        $page = new Crawler($this->actingAs($user)
            ->withSession(['_old_input' => ['status' => 'invalid', 'score' => '30'], 'errors' => $errors])
            ->get($url)->assertOk()->getContent());
        $group = $page->filter('fieldset[aria-invalid="true"]');
        $this->assertCount(1, $group);
        $this->assertCount(0, $group->filter('input[checked]'));
        $this->assertSame('Выберите допустимый статус.', $group->filter('#'.$group->attr('aria-describedby').'[role="alert"]')->text());
        $this->assertSame('30', $page->filter('input[name="score"]')->attr('value'));
    }

    public function test_unpaid_cannot_write_progress(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/dvaram/visualdcs/verb/'.rawurlencode('vdcs:v1:verb:ah').'/progress', [
                'status' => 'completed',
            ])
            ->assertNotFound();

        $this->assertSame(0, ExternalLearningProgress::query()->count());
    }
}
