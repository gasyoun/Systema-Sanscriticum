<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\StoryPostResource;
use App\Models\StoryPost;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class StoryPostLaneLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_story_queue_names_the_two_publishing_lanes_in_russian(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        foreach ([
            [StoryPost::LANE_CHANNEL, StoryPost::STATUS_DRAFT, 'Синтетика канал черновик'],
            [StoryPost::LANE_PERSONA, StoryPost::STATUS_DRAFT, 'Синтетика персона черновик'],
            [StoryPost::LANE_PERSONA, StoryPost::STATUS_APPROVED, 'Синтетика персона одобрено'],
        ] as [$lane, $status, $payload]) {
            StoryPost::create([
                'lane' => $lane,
                'status' => $status,
                'payload' => $payload,
                'kind' => StoryPost::KIND_TEXT,
                'publish_at' => now()->addDay(),
            ]);
        }

        $url = StoryPostResource::getUrl('index', panel: 'admin');
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $response = $this->get($url)->assertOk();
        $page = new Crawler($response->getContent());

        $labels = [];
        foreach ($page->filter('table tr') as $row) {
            $record = new Crawler($row);
            if ($record->filter('td.fi-table-cell-payload')->count() !== 1) {
                continue;
            }

            $labels[$record->filter('td.fi-table-cell-payload')->text()] =
                $record->filter('td.fi-table-cell-lane')->text();
        }

        $this->assertSame('Канал (пост)', $labels['Синтетика канал черновик']);
        $this->assertSame('Сториз персоны', $labels['Синтетика персона черновик']);
        $this->assertSame('Сториз персоны', $labels['Синтетика персона одобрено']);
        $this->assertCount(3, $labels);

        Queue::assertNothingPushed();
    }
}
