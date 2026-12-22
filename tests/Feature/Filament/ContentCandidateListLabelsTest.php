<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ContentCandidateResource;
use App\Filament\Resources\ContentCandidateResource\Pages\ListContentCandidates;
use App\Models\ContentCandidate;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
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
}
