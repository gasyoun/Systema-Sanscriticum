<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramBusiness;

use App\Filament\Resources\TelegramBusinessStoryPublicationResource;
use App\Filament\Resources\TelegramBusinessStoryPublicationResource\Pages\ListTelegramBusinessStoryPublications;
use App\Models\TelegramBusinessStoryPublication;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramBusinessStoryPublicationReadQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_batches_duplicate_sources_and_preserves_links(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::ADMIN, 'is_admin' => true]));

        $first = $this->receipt(101, ['source_post' => ['chat' => ['username' => '@fixture_story']]]);
        $second = $this->receipt(102, ['cta_url' => 'https://t.me/fixture_backup/7']);

        $expected = [$first->id => null, $second->id => null];
        foreach (range(1, 6) as $i) {
            $source = $i === 6 ? $second : $first;
            $row = $this->receipt(102 + $i, ['duplicate_of_id' => $source->id, 'status' => 'duplicate']);
            $expected[$row->id] = $source->is($first) ? 'https://t.me/fixture_story/101' : 'https://t.me/fixture_backup/7';
        }

        $page = new ListTelegramBusinessStoryPublications;
        $page->setId('fixture-story-publications');
        $page->mountInteractsWithTable();
        $page->bootedInteractsWithTable();

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $rows = $page->getFilteredSortedTableQuery()->get();
            $this->assertCount(8, $rows);
            $column = $page->getTable()->getColumn('near_match_url');
            foreach ($rows as $record) {
                $column->record($record);
                $this->assertSame($expected[$record->id], $column->getState());
                $this->assertSame($expected[$record->id], $column->getUrl());
            }

            // The list and one eager load, with no row-by-row SELECT.
            $this->assertCount(2, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->get(TelegramBusinessStoryPublicationResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Похожее видео')
            ->assertSee('https://t.me/fixture_story/101')
            ->assertSee('https://t.me/fixture_backup/7');

        Queue::assertNothingPushed();
    }

    private function receipt(int $message, array $attributes): TelegramBusinessStoryPublication
    {
        return TelegramBusinessStoryPublication::create($attributes + [
            'source_chat_id' => '-1000000111',
            'source_message_id' => $message,
            'status' => 'published',
        ]);
    }
}
