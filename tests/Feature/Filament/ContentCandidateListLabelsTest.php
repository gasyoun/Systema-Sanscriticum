<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ContentCandidateResource;
use App\Filament\Resources\ContentCandidateResource\Pages\ListContentCandidates;
use App\Models\ContentCandidate;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class ContentCandidateListLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_list_localizes_codes_without_changing_records(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.content_from_lectures' => true]);
        $fixtures = [
            ['clip', 'draft', 'Клип', 'Черновик'],
            ['social_post', 'accepted', 'Соцсеть', 'Принят'],
            ['faq_draft', 'published', 'FAQ', 'Опубликован'],
            ['article', 'discarded', 'Статья', 'Отклонён'],
            ['study_artifact', 'failed', 'Учебный материал', 'Ошибка'],
            ['email_blast', 'scheduled', 'Рассылка', 'Запланирован'],
            ['vk_post', 'draft', 'Пост ВК', 'Черновик'],
            ['fixture-type', 'fixture-status', 'fixture-type', 'fixture-status'],
        ];
        $records = [];
        foreach ($fixtures as $i => [$type, $status]) {
            $id = DB::table('content_candidates')->insertGetId(['type' => $type, 'status' => $status, 'title' => 'Учебная фикстура '.$i, 'created_at' => now(), 'updated_at' => now()]);
            $records[] = ContentCandidate::findOrFail($id);
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $this->get(ContentCandidateResource::getUrl('index'))->assertOk();
        $component = Livewire::test(ListContentCandidates::class);
        foreach ($fixtures as $i => [$type, $status, $typeLabel, $statusLabel]) {
            $component->assertTableColumnFormattedStateSet('type', $typeLabel, $records[$i]);
            $component->assertTableColumnFormattedStateSet('status', $statusLabel, $records[$i]);
            $this->assertSame($type, $records[$i]->fresh()->type);
            $this->assertSame($status, $records[$i]->fresh()->status);
        }
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    public function test_content_list_can_filter_existing_vk_and_scheduled_codes(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['features.content_from_lectures' => true]);
        $fixtures = [
            [ContentCandidate::TYPE_VK_POST, ContentCandidate::STATUS_DRAFT],
            [ContentCandidate::TYPE_VK_POST, ContentCandidate::STATUS_SCHEDULED],
            [ContentCandidate::TYPE_EMAIL_BLAST, ContentCandidate::STATUS_SCHEDULED],
            [ContentCandidate::TYPE_ARTICLE, ContentCandidate::STATUS_DRAFT],
            ['fixture-type', 'fixture-status'],
        ];
        $records = [];
        foreach ($fixtures as $i => [$type, $status]) {
            $id = DB::table('content_candidates')->insertGetId([
                'type' => $type, 'status' => $status, 'title' => 'Fixture candidate '.$i,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $records[] = ContentCandidate::findOrFail($id);
        }
        [$vkDraft, $vkScheduled, $emailScheduled, $articleDraft, $unknown] = $records;
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $response = $this->get(ContentCandidateResource::getUrl('index'))->assertOk()
            ->assertSeeText('Пост ВК')->assertSeeText('Запланирован');
        $page = new Crawler($response->getContent());
        $vkOption = $page->filter('option[value="vk_post"]');
        $scheduledOption = $page->filter('option[value="scheduled"]');
        $this->assertCount(1, $vkOption);
        $this->assertSame('Пост ВК', $vkOption->text());
        $this->assertCount(1, $scheduledOption);
        $this->assertSame('Запланирован', $scheduledOption->text());

        $table = Livewire::test(ListContentCandidates::class)->assertCanSeeTableRecords($records);
        $this->assertSame('Пост ВК', $table->instance()->getTable()->getFilter('type')->getOptions()[ContentCandidate::TYPE_VK_POST]);
        $this->assertSame('Запланирован', $table->instance()->getTable()->getFilter('status')->getOptions()[ContentCandidate::STATUS_SCHEDULED]);
        $table->filterTable('type', ContentCandidate::TYPE_VK_POST)
            ->assertCanSeeTableRecords([$vkDraft, $vkScheduled])
            ->assertCanNotSeeTableRecords([$emailScheduled, $articleDraft, $unknown])
            ->filterTable('status', ContentCandidate::STATUS_SCHEDULED)
            ->assertCanSeeTableRecords([$vkScheduled])
            ->assertCanNotSeeTableRecords([$vkDraft, $emailScheduled, $articleDraft, $unknown])
            ->removeTableFilter('type')
            ->assertCanSeeTableRecords([$vkScheduled, $emailScheduled])
            ->assertCanNotSeeTableRecords([$vkDraft, $articleDraft, $unknown])
            ->removeTableFilter('status')
            ->assertCanSeeTableRecords($records);

        foreach ($records as $record) {
            $this->assertSame($record->getAttributes(), $record->fresh()->getAttributes());
        }
        $this->assertSame(count($records), ContentCandidate::count());
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_content_list_omits_draft_payload_and_unused_lesson_attributes(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['features.content_from_lectures' => true]);
        $course = Course::factory()->create();
        $lesson = Lesson::factory()->for($course)->create(['title' => 'Учебная лекция']);
        $body = str_repeat('Синтетический текст черновика. ', 100);
        $id = DB::table('content_candidates')->insertGetId([
            'type' => ContentCandidate::TYPE_ARTICLE,
            'status' => ContentCandidate::STATUS_DRAFT,
            'lesson_id' => $lesson->id,
            'title' => 'Учебный контент-кандидат',
            'body' => $body,
            'quote' => 'Синтетическая цитата',
            'meta' => json_encode(['fixture' => str_repeat('a', 1000)]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $candidate = ContentCandidate::findOrFail($id);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));
        $this->get(ContentCandidateResource::getUrl('index'))->assertOk()
            ->assertSeeText($candidate->title)
            ->assertSeeText($lesson->title)
            ->assertDontSeeText('Синтетический текст черновика.');
        $component = Livewire::test(ListContentCandidates::class)->assertCanSeeTableRecords([$candidate]);
        $row = $component->instance()->getTableRecords()->first();
        $this->assertSame($candidate->id, $row->id);
        $this->assertSame($lesson->title, $row->lesson->title);
        $this->assertArrayNotHasKey('body', $row->getAttributes());
        $this->assertArrayNotHasKey('quote', $row->getAttributes());
        $this->assertArrayNotHasKey('meta', $row->getAttributes());
        $this->assertEqualsCanonicalizing(['id', 'title'], array_keys($row->lesson->getAttributes()));

        // Individual record actions still resolve the complete candidate.
        $resolved = $component->instance()->getTableRecord((string) $candidate->id);
        $this->assertSame($candidate->getAttributes(), $resolved->getAttributes());
        $this->assertSame($candidate->getAttributes(), $candidate->fresh()->getAttributes());
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }
}
