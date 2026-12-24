<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class SrsCabinetCatalogReadProjectionTest extends TestCase
{
    use RefreshDatabase;

    private array $srsEnv;

    protected function setUp(): void
    {
        $this->srsEnv = [getenv('SRS_ENABLED'), $_ENV['SRS_ENABLED'] ?? null, $_SERVER['SRS_ENABLED'] ?? null];
        putenv('SRS_ENABLED=true');
        $_ENV['SRS_ENABLED'] = $_SERVER['SRS_ENABLED'] = 'true';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        [$value, $env, $server] = $this->srsEnv;
        putenv($value === false ? 'SRS_ENABLED' : 'SRS_ENABLED='.$value);
        unset($_ENV['SRS_ENABLED'], $_SERVER['SRS_ENABLED']);
        if ($env !== null) {
            $_ENV['SRS_ENABLED'] = $env;
        }
        if ($server !== null) {
            $_SERVER['SRS_ENABLED'] = $server;
        }

        parent::tearDown();
    }

    public function test_cabinet_gallery_loads_only_displayed_fields_without_changing_visibility_filters_or_order(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $this->actingAs($owner);
        $sanskrit = SrsNoteType::create([
            'key' => 'catalog_fixture_sa', 'name' => 'Учебный тип', 'language' => 'sa', 'fields' => ['iast', 'translation'],
        ]);
        $hindi = SrsNoteType::create([
            'key' => 'catalog_fixture_hi', 'name' => 'Учебный тип', 'language' => 'hi', 'fields' => ['devanagari', 'translation'],
        ]);
        $fallback = $this->deck($sanskrit, 'A System fixture', ['visibility' => 'system', 'slug' => null]);
        $parent = $this->deck($sanskrit, 'Hidden partition parent', ['visibility' => 'system']);
        $child = $this->deck($sanskrit, 'B System segment', ['visibility' => 'system', 'parent_deck_id' => $parent->id]);
        $public = $this->deck($sanskrit, 'A Public fixture', ['topic' => 'roots', 'size_tier' => 'medium', 'difficulty' => 'advanced']);
        $otherLanguage = $this->deck($hindi, 'Hindi fixture', ['topic' => 'roots', 'size_tier' => 'medium', 'difficulty' => 'advanced']);
        $own = $this->deck($sanskrit, 'B Own fixture', ['visibility' => 'private', 'user_id' => $owner->id, 'topic' => 'roots', 'size_tier' => 'medium', 'difficulty' => 'advanced']);
        $this->deck($sanskrit, 'C Foreign fixture', ['visibility' => 'private', 'user_id' => $foreign->id, 'topic' => 'roots', 'size_tier' => 'medium', 'difficulty' => 'advanced']);
        $many = [];
        for ($i = 1; $i <= 36; $i++) {
            $many[] = $this->deck($sanskrit, sprintf('Z Public fixture %02d', $i));
        }

        foreach ([$fallback, $fallback, $child, $public, $own, $otherLanguage] as $deck) {
            $deck->cards()->create(['direction' => 'front_back', 'fields' => ['iast' => 'fixture', 'translation' => 'учебное']]);
        }

        $all = [];
        foreach ([
            ['/dvaram/koloda', [$fallback, $child, $public, $own, ...$many]],
            ['/dvaram/koloda?topic=roots&size=medium&difficulty=advanced', [$public, $own]],
            ['/dvaram/koloda?lang=hi&topic=roots', [$otherLanguage]],
            ['/dvaram/koloda?lang=all&difficulty=advanced', [$public, $own, $otherLanguage]],
            ['/dvaram/koloda?lang=hi&topic=script', []],
        ] as [$url, $expected]) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get($url)->assertOk();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }

            $page = new Crawler($response->getContent());
            $links = $page->filterXPath('//ul[@class="space-y-3"]/li/a');
            $this->assertSame(
                array_map(fn (SrsDeck $deck): string => url('/dvaram/koloda/'.($deck->slug !== null && $deck->slug !== '' ? $deck->slug : 'id-'.$deck->id)), $expected),
                $links->each(fn (Crawler $anchor): ?string => $anchor->attr('href')),
            );
            foreach ($expected as $i => $deck) {
                $this->assertStringContainsString($deck->name, $links->eq($i)->text());
            }
            if ($url === '/dvaram/koloda') {
                $this->assertStringContainsString('2 карточки', $links->first()->text());
                $this->assertStringContainsString('1 карточка', $links->eq(1)->text());
                $this->assertStringContainsString('Корни', $links->eq(2)->text());
                $this->assertStringContainsString('Продвинутый', $links->eq(2)->text());
                $this->assertStringContainsString('Средняя (100–999)', $links->eq(2)->text());
                $this->assertStringContainsString('Санскрит', $links->eq(2)->text());
                $this->assertStringContainsString('1 карточка', $links->eq(3)->text());
                $this->assertStringContainsString('0 карточек', $links->eq(4)->text());
            } elseif ($expected === []) {
                $response->assertSeeText('По этим фильтрам колоды не найдены.')->assertSeeText('Сбросить фильтры');
            } elseif ($url === '/dvaram/koloda?lang=hi&topic=roots') {
                $this->assertStringContainsString('Хинди', $links->first()->text());
            }
            $decks = $response->viewData('decks');
            $this->assertSame(array_map(fn (SrsDeck $deck) => $deck->id, $expected), $decks->modelKeys());

            $reads = array_values(array_filter($queries, fn (array $entry) => str_contains(strtolower($entry['query']), 'srs_decks')));
            $this->assertCount(1, $reads);
            $this->assertSame([], array_values(array_filter($queries, fn (array $entry) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $entry['query']) === 1)));
            $all[] = $decks;
        }

        foreach ($all as $rows) {
            foreach ($rows as $row) {
                $this->assertEqualsCanonicalizing(
                    ['id', 'slug', 'name', 'language', 'topic', 'size_tier', 'difficulty', 'cards_count'],
                    array_keys($row->getAttributes()),
                );
            }
        }

        $this->assertDatabaseCount('activity_events', 0);
        $this->assertDatabaseCount('srs_review_logs', 0);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    /** @param array<string, mixed> $overrides */
    private function deck(SrsNoteType $type, string $name, array $overrides = []): SrsDeck
    {
        return SrsDeck::create(array_replace([
            'note_type_id' => $type->id,
            'name' => $name,
            'slug' => str_replace(' ', '-', strtolower($name)),
            'language' => $type->language,
            'visibility' => 'public',
            'topic' => 'lexicon',
            'size_tier' => 'small',
            'difficulty' => 'beginner',
            'description' => str_repeat('Synthetic gallery deck description. ', 160),
            'tags' => array_map(fn (int $n): string => 'fixture-tag-'.$n, range(1, 25)),
        ], $overrides));
    }
}
