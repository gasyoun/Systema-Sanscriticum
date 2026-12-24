<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\ExternalLearningProgress;
use App\Models\User;
use App\Models\VisualDcsRelease;
use App\Models\VisualDcsUnit;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class VisibleProgressProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_reads_current_visible_progress_without_touching_other_history(): void
    {
        config([
            'features.visualdcs_verb' => true,
            'visualdcs.page_size' => 2,
            'visualdcs.preview_limit' => 2,
            'visualdcs.provider' => 'fixture-provider',
        ]);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $reader = User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]);
        $previewReader = User::factory()->create();
        // Treat activity tracking as throttled; do not contact Redis or record activity on the list GET.
        Redis::shouldReceive('set')->once()
            ->with("activity:throttled:{$previewReader->id}", '1', 'EX', 60, 'NX')
            ->andReturn(false);
        $release = VisualDcsRelease::create([
            'release_id' => 'fixture-progress-read',
            'contract_version' => 'v1',
            'manifest_hash' => str_repeat('a', 64),
            'status' => VisualDcsRelease::STATUS_PROMOTED,
            'storage_path' => 'fixture-unused',
            'promoted_at' => now()->subDay(),
        ]);

        foreach ([
            ['alpha', 'full'],
            ['beta', 'attested'],
            ['gamma', 'full'],
            ['delta', 'full'],
        ] as $i => [$name, $tier]) {
            VisualDcsUnit::create([
                'visualdcs_release_id' => $release->id,
                'surface' => 'verb',
                'unit_id' => 'fixture-'.$name,
                'tier' => $tier,
                'title' => 'Учебная карточка '.$name,
                'title_lower' => 'учебная карточка '.$name,
                'sort_order' => $i,
                'summary' => [],
                'detail' => [],
            ]);
        }
        $this->progress($reader, 'fixture-alpha', 'started');
        $this->progress($reader, 'fixture-beta', 'completed');
        $this->progress($reader, 'fixture-gamma', 'mastered');
        $this->progress($reader, 'fixture-delta', 'completed', surface: 'nominal');
        $this->progress($reader, 'fixture-delta', 'completed', provider: 'unrelated-fixture-provider');
        $this->progress($previewReader, 'fixture-alpha', 'completed');

        for ($i = 1; $i <= 120; $i++) {
            $this->progress($reader, 'fixture-history-'.$i, 'completed');
        }

        $this->actingAs($reader);
        [$one, $oneReads] = $this->getIndex();
        [$two, $twoReads] = $this->getIndex('?page=2');
        [$search, $searchReads] = $this->getIndex('?q=GaMmA');
        [$noMatch, $noMatchReads] = $this->getIndex('?q=absent-fixture');
        [$pastEnd, $pastEndReads] = $this->getIndex('?page=10');
        $this->actingAs($previewReader);
        [$preview, $previewReads] = $this->getIndex();

        $this->assertSame([
            'Учебная карточка alpha full · started',
            'Учебная карточка beta attested · completed',
        ], $this->cards($one));
        $this->assertSame([
            'Учебная карточка gamma full · mastered',
            'Учебная карточка delta full',
        ], $this->cards($two));
        $this->assertSame(['Учебная карточка gamma full · mastered'], $this->cards($search));
        $noMatch->assertSeeText('По запросу ничего не найдено.');
        $pastEnd->assertSeeText('На этой странице нет записей.');
        $this->assertSame([
            'Учебная карточка alpha full · completed',
            'Учебная карточка gamma full',
        ], $this->cards($preview));
        $preview->assertSeeText('Показаны только частотные единицы.');

        $allReads = [$oneReads, $twoReads, $searchReads, $noMatchReads, $pastEndReads, $previewReads];
        $this->assertSame([1, 1, 1, 0, 0, 1], array_map('count', $allReads));
        foreach ([
            [$oneReads, $reader, ['fixture-alpha', 'fixture-beta']],
            [$twoReads, $reader, ['fixture-gamma', 'fixture-delta']],
            [$searchReads, $reader, ['fixture-gamma']],
            [$previewReads, $previewReader, ['fixture-alpha', 'fixture-gamma']],
        ] as [$reads, $owner, $ids]) {
            $this->assertStringStartsWith('select object_id, status from external_learning_progress', $reads[0]['query']);
            $this->assertSame([$owner->id, 'fixture-provider', 'verb', ...$ids], $reads[0]['bindings']);
        }
    }

    private function progress(
        User $user,
        string $id,
        string $status,
        string $surface = 'verb',
        string $provider = 'fixture-provider',
    ): void {
        ExternalLearningProgress::create([
            'user_id' => $user->id,
            'provider' => $provider,
            'object_id' => $id,
            'surface' => $surface,
            'status' => $status,
            'last_seen_at' => now(),
            'metadata' => ['fixture' => str_repeat('x', 500)],
        ]);
    }

    /** @return array{TestResponse, list<array<string, mixed>>} */
    private function getIndex(string $query = ''): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get('/dvaram/visualdcs/verb'.$query)->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $progress = [];
        foreach ($queries as $entry) {
            $sql = strtolower(str_replace(['"', chr(96)], '', $entry['query']));
            if (str_contains($sql, 'from external_learning_progress') && str_contains($sql, 'surface = ?')) {
                $progress[] = ['query' => $sql, 'bindings' => $entry['bindings']];
            }
        }
        $this->assertSame([], array_values(array_filter($queries, fn (array $entry): bool => preg_match('/^\s*(insert|update|delete|replace)\b/i', $entry['query']) === 1)));

        return [$response, $progress];
    }

    /** @return list<string> */
    private function cards(TestResponse $response): array
    {
        return (new Crawler($response->getContent()))
            ->filterXPath('//a[contains(@href, "/dvaram/visualdcs/verb/") and ./p]')
            ->each(fn (Crawler $row): string => $row->text());
    }
}
