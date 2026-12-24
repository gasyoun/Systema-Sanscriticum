<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\VisualDcsRelease;
use App\Models\VisualDcsUnit;
use App\Services\Learning\ExternalLearningCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExternalLearningCatalogProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_hydrates_summary_columns_but_detail_remains_available(): void
    {
        config(['visualdcs.preview_limit' => 2, 'visualdcs.page_size' => 3]);
        $release = VisualDcsRelease::create([
            'release_id' => 'synthetic-projection-promoted',
            'contract_version' => 'v1',
            'manifest_hash' => str_repeat('a', 64),
            'status' => VisualDcsRelease::STATUS_PROMOTED,
            'storage_path' => 'synthetic-unused-path',
            'promoted_at' => now()->subDay(),
        ]);
        $staged = VisualDcsRelease::create([
            'release_id' => 'synthetic-projection-staged',
            'contract_version' => 'v1',
            'manifest_hash' => str_repeat('b', 64),
            'status' => VisualDcsRelease::STATUS_STAGED,
            'storage_path' => 'synthetic-unused-staged-path',
        ]);

        $detail = str_repeat('x', 32000);
        foreach ([
            ['title' => 'alpha one', 'tier' => 'full'],
            ['title' => 'beta two', 'tier' => 'attested'],
            ['title' => 'alpha three', 'tier' => 'full'],
            ['title' => 'gamma four', 'tier' => 'full'],
            ['title' => 'delta five', 'tier' => 'full'],
            ['title' => 'epsilon six', 'tier' => 'full'],
        ] as $index => $attributes) {
            $number = $index + 1;
            VisualDcsUnit::create($attributes + [
                'visualdcs_release_id' => $release->id,
                'surface' => 'verb',
                'unit_id' => 'fixture-'.$number,
                'title_lower' => $attributes['title'],
                'sort_order' => $number,
                'summary' => ['rank' => $number],
                'detail' => ['payload' => $detail],
            ]);
        }
        VisualDcsUnit::create([
            'visualdcs_release_id' => $staged->id,
            'surface' => 'verb',
            'unit_id' => 'staged-only',
            'tier' => 'full',
            'title' => 'staged',
            'title_lower' => 'staged',
            'sort_order' => 0,
            'summary' => ['rank' => 0],
            'detail' => ['payload' => 'not promoted'],
        ]);

        $catalog = app(ExternalLearningCatalog::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $page = $catalog->page('verb', false, true, 1, 3);
            $queries = collect(DB::getQueryLog())->pluck('query')->map(
                fn (string $sql) => strtolower(str_replace(['"', '`'], '', $sql))
            )->filter(
                fn (string $sql) => str_contains($sql, 'from visualdcs_units')
                    && str_contains($sql, 'order by sort_order')
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $queries);
        $this->assertStringContainsString(
            'select unit_id, surface, tier, title, summary from visualdcs_units',
            $queries->first(),
        );
        $this->assertSame(6, $page['total']);
        $this->assertSame(['fixture-1', 'fixture-2', 'fixture-3'], array_column($page['items'], 'id'));
        $this->assertSame([1, 2, 3], array_column($page['items'], 'rank'));
        foreach ($page['items'] as $item) {
            $this->assertArrayNotHasKey('payload', $item);
        }

        $fullOnly = $catalog->page('verb', false, false, 1, 10);
        $this->assertSame(5, $fullOnly['total']);
        $this->assertSame(['fixture-1', 'fixture-3', 'fixture-4', 'fixture-5', 'fixture-6'], array_column($fullOnly['items'], 'id'));

        $preview = $catalog->page('verb', true, true, 1, 10);
        $this->assertSame(2, $preview['total']);
        $this->assertSame(['fixture-1', 'fixture-3'], array_column($preview['items'], 'id'));

        $search = $catalog->page('verb', false, true, 1, 10, 'alpha');
        $this->assertSame(2, $search['total']);
        $this->assertSame(['fixture-1', 'fixture-3'], array_column($search['items'], 'id'));

        $pastEnd = $catalog->page('verb', false, true, 10, 3);
        $this->assertSame(6, $pastEnd['total']);
        $this->assertSame([], $pastEnd['items']);

        $found = $catalog->find('fixture-1');
        $this->assertSame(1, $found['rank']);
        $this->assertSame($detail, $found['payload']);
        $this->assertNull($catalog->find('staged-only'));
    }
}
