<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\VisualDcsRelease;
use App\Models\VisualDcsUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class VisualDcsPreviewTitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_previews_have_distinct_page_titles_matching_their_content(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config([
            'features.visualdcs_verb' => true,
            'features.visualdcs_nominal' => true,
            'features.visualdcs_passage' => true,
        ]);
        $release = VisualDcsRelease::query()->create([
            'release_id' => 'fixture-preview-titles',
            'contract_version' => 'v1',
            'manifest_hash' => str_repeat('a', 64),
            'status' => VisualDcsRelease::STATUS_PROMOTED,
            'storage_path' => 'fixture-preview-titles',
            'promoted_at' => now(),
        ]);
        $surfaces = [
            'verb' => ['глагол', 'Синтетический корень'],
            'nominal' => ['имя', 'Синтетическая форма'],
            'passage' => ['пассаж', 'Синтетический отрывок'],
        ];
        foreach ($surfaces as $surface => [, $card]) {
            VisualDcsUnit::query()->create([
                'visualdcs_release_id' => $release->id,
                'surface' => $surface,
                'unit_id' => 'fixture-preview-'.$surface,
                'tier' => 'full',
                'title' => $card,
                'title_lower' => mb_strtolower($card, 'UTF-8'),
                'sort_order' => 1,
                'summary' => [],
                'detail' => [],
            ]);
        }

        $titles = [];
        foreach ($surfaces as $surface => [$label, $card]) {
            $response = $this->get(route('visualdcs.preview', $surface))->assertOk()->assertSeeText($card);
            $page = new Crawler($response->getContent());
            $this->assertCount(1, $page->filter('head title'));
            $titles[$surface] = $page->filter('head title')->text();
            $this->assertSame('Просмотр: '.$label, $page->filter('main h1')->text());
        }

        $this->assertSame([
            'verb' => 'Просмотр VisualDCS: глагол | ОРС',
            'nominal' => 'Просмотр VisualDCS: имя | ОРС',
            'passage' => 'Просмотр VisualDCS: пассаж | ОРС',
        ], $titles);
    }
}
