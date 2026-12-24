<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class GrammarLabSearchNoHitReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_avoids_the_source_read_only_when_there_are_no_matches(): void
    {
        config([
            'features.grammar_lab' => true,
            'features.grammar_lab_semantic' => false,
            'grammar_lab.search.top_k' => 3,
        ]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        $student = User::factory()->create();
        GrammarLabEntitlement::create(['user_id' => $student->id, 'grant_kind' => 'pilot']);
        $this->actingAs($student);

        $summary = str_repeat('Учебный пример. ', 19);
        $topics = [];
        for ($i = 8; $i >= 1; $i--) {
            $topics[$i] = $this->topic(sprintf('fixture-tie-%02d', $i), 'падеж', $summary);
        }
        for ($i = 1; $i <= 36; $i++) {
            $this->topic(sprintf('fixture-unrelated-%02d', $i), 'отдельность', 'Иное уточнение.');
        }
        $this->topic('fixture-retired', 'падеж', $summary, status: 'retired');
        $withoutSources = $this->topic('fixture-short', 'выделение', 'Краткое объяснение.', withSources: false);

        $expected = [$topics[1], $topics[2], $topics[3]];
        // Check the existing relation's label order on the same driver, without
        // imposing a new ordering contract for a relation with no ORDER BY.
        $original = GrammarTopic::query()->where('status', 'published')
            ->with('sources:id,grammar_topic_id,family,anchor_type')
            ->get(['id', 'topic_id', 'slug', 'title_ru', 'summary_ru', 'cluster', 'aliases'])
            ->keyBy('id');
        $labels = [];
        foreach ($expected as $topic) {
            $labels[$topic->id] = $original[$topic->id]->sources
                ->map(fn ($source): string => match ($source->family) {
                    'whitney' => 'Whitney',
                    'zalizniak' => 'Зализняк',
                    default => $source->anchor_type,
                })->unique()->values()->all();
            $this->assertEqualsCanonicalizing(['Whitney', 'dictionary-word', 'Зализняк', 'corpus-token'], $labels[$topic->id]);
        }

        [$json, $jsonReads] = $this->search('падеж', json: true);
        $results = $json->json('results');
        $this->assertSame(array_map(fn (GrammarTopic $topic) => $topic->topic_id, $expected), array_column($results, 'topic_id'));
        $this->assertCount(1, array_unique(array_column($results, 'score')));
        $this->assertSame(8.7787, $results[0]['score']);
        $snippet = rtrim(mb_substr($summary, 0, 217, 'UTF-8')).'…';
        foreach ($results as $i => $r) {
            $this->assertSame($labels[$expected[$i]->id], $r['sources']);
            $this->assertSame($snippet, $r['snippet']);
        }

        [$html, $htmlReads] = $this->search('падеж');
        $page = new Crawler($html->getContent());
        $list = $page->filterXPath('//ol[@class="space-y-3"]');
        $this->assertSame(
            array_map(fn (GrammarTopic $topic): string => route('student.grammar-lab.show', $topic->slug), $expected),
            $list->filter('a')->each(fn (Crawler $anchor): ?string => $anchor->attr('href')),
        );
        foreach ($list->filter('li') as $i => $row) {
            $this->assertStringContainsString(implode(' · ', $labels[$expected[$i]->id]), $row->textContent);
            $this->assertStringContainsString($snippet, $row->textContent);
        }

        [$single, $singleReads] = $this->search('выделение', json: true);
        $single->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.topic_id', $withoutSources->topic_id)
            ->assertJsonPath('results.0.sources', [])
            ->assertJsonPath('results.0.snippet', 'Краткое объяснение.');

        [$empty, $emptyReads] = $this->search('несуществующееслово', json: true);
        $empty->assertJsonPath('results', []);
        [$emptyHtml, $emptyHtmlReads] = $this->search('несуществующееслово');
        $emptyHtml->assertSeeText('Ничего не нашлось по «несуществующееслово».');

        config(['grammar_lab.search.top_k' => 1]);
        [$narrow, $narrowReads] = $this->search('падеж', json: true);
        $narrow->assertJsonPath('results', [$results[0]]);

        foreach ([$jsonReads, $htmlReads, $singleReads, $narrowReads] as $reads) {
            $this->assertCount(1, $reads);
            $this->assertSame($jsonReads[0]['query'], $reads[0]['query']);
            $this->assertSame($jsonReads[0]['bindings'], $reads[0]['bindings']);
        }
        $sql = strtolower(str_replace(['"', chr(96)], '', $jsonReads[0]['query']));
        $this->assertStringStartsWith('select id, grammar_topic_id, family, anchor_type from grammar_topic_sources', $sql);
        $this->assertMatchesRegularExpression('/grammar_topic_id in \([\d, ]+\)/', $sql);
        preg_match('/grammar_topic_id in \(([\d, ]+)\)/', $sql, $match);
        $this->assertEqualsCanonicalizing($original->modelKeys(), array_map('intval', explode(',', $match[1])));
        $this->assertSame([], $emptyReads);
        $this->assertSame([], $emptyHtmlReads);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function topic(string $id, string $alias, string $summary, string $status = 'published', bool $withSources = true): GrammarTopic
    {
        $topic = GrammarTopic::create([
            'topic_id' => $id,
            'slug' => $id,
            'status' => $status,
            'title_ru' => 'Учебная тема',
            'summary_ru' => $summary,
            'aliases' => ['ru' => [$alias]],
            'payload' => [],
            'content_hash' => str_repeat('a', 64),
        ]);

        if ($withSources) {
            foreach ([
                ['whitney', 'section'],
                ['dictionary', 'dictionary-word'],
                ['zalizniak', 'reference'],
                ['whitney', 'page'],
                ['corpus', 'corpus-token'],
            ] as $i => [$family, $type]) {
                $topic->sources()->create([
                    'topic_id' => $id,
                    'family' => $family,
                    'anchor_type' => $type,
                    'anchor_id' => 'fixture-'.$i,
                    'source_dataset' => 'synthetic-fixture',
                    'payload' => [],
                ]);
            }
        }

        return $topic;
    }

    /** @return array{TestResponse, list<array<string, mixed>>} */
    private function search(string $query, bool $json = false): array
    {
        $url = route('student.grammar-lab.search', ['q' => $query, ...($json ? ['format' => 'json'] : [])]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = ($json ? $this->getJson($url) : $this->get($url))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $reads = array_values(array_filter($queries, fn (array $entry) => str_contains(strtolower($entry['query']), 'grammar_topic_sources')));
        $this->assertSame([], array_values(array_filter($queries, fn (array $entry) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $entry['query']) === 1)));

        return [$response, $reads];
    }
}
