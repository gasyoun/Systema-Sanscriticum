<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarBookmark;
use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;
use App\Models\GrammarTopicView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class GrammarLabRecentTopicsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Redis::shouldReceive('set')->andReturn(false);
        config(['features.grammar_lab' => true]);
    }

    public function test_repeat_views_do_not_displace_other_recent_topics(): void
    {
        $student = $this->openLab();
        $newest = $this->topic('latest-topic');
        $archived = $this->topic('archived-topic', 'retired');
        $earlier = $this->topic('earlier-topic');
        $clock = now()->startOfDay()->addHours(10)->toImmutable();

        foreach (array_merge(
            [[$earlier, 3], [$archived, 3]],
            array_map(fn (int $offset): array => [$newest, $offset], range(4, 43)),
        ) as [$topic, $offset]) {
            GrammarTopicView::query()->create([
                'user_id' => $student->id,
                'topic_id' => $topic->topic_id,
                'viewed_at' => $clock->addMinutes($offset),
            ]);
        }
        GrammarBookmark::query()->create(['user_id' => $student->id, 'topic_id' => $earlier->topic_id]);

        $page = $this->history();
        $rows = $this->recentRows($page);
        $links = $rows->filter('a')->each(fn (Crawler $anchor): string => $anchor->text());
        $archivedRows = $rows->reduce(fn (Crawler $row): bool => str_contains($row->text(), $archived->title_ru));
        $this->assertSame($earlier->title_ru, $page->filterXPath('//h2[normalize-space(.)="Закладки"]/following-sibling::ul[1]//a')->text());
        $this->assertDatabaseCount('grammar_topic_views', 42);
        $this->assertDatabaseCount('grammar_bookmarks', 1);

        $this->assertSame([
            'rows' => 3,
            'distinctLinkLabels' => [$newest->title_ru, $earlier->title_ru],
            'archivedRows' => 1,
        ], [
            'rows' => $rows->count(),
            'distinctLinkLabels' => array_values(array_unique($links)),
            'archivedRows' => $archivedRows->count(),
        ]);
        $this->assertStringContainsString($clock->addMinutes(43)->format('d.m.Y H:i'), $rows->eq(0)->text());
        $this->assertStringContainsString('Снято с публикации', $rows->eq(1)->text());
        $this->assertCount(0, $archivedRows->filter('a'));
        $this->assertSame(route('student.grammar-lab.show', $earlier->slug), $rows->eq(2)->filter('a')->attr('href'));
    }

    public function test_recent_topics_still_has_a_limit_of_forty(): void
    {
        $student = $this->openLab();
        $clock = now()->startOfDay();

        foreach (range(1, 41) as $number) {
            $topic = $this->topic('fixture-'.$number);
            GrammarTopicView::query()->create([
                'user_id' => $student->id,
                'topic_id' => $topic->topic_id,
                'viewed_at' => $clock->copy()->addMinutes($number),
            ]);
        }

        $rows = $this->recentRows($this->history());
        $this->assertCount(40, $rows);
        $this->assertSame(route('student.grammar-lab.show', 'fixture-41'), $rows->first()->filter('a')->attr('href'));
        $this->assertSame(route('student.grammar-lab.show', 'fixture-2'), $rows->last()->filter('a')->attr('href'));
        $this->assertDatabaseCount('grammar_topic_views', 41);
    }

    private function openLab(): User
    {
        $student = User::factory()->create(['role' => null]);
        GrammarLabEntitlement::query()->create(['user_id' => $student->id, 'grant_kind' => 'pilot']);
        $this->actingAs($student);

        return $student;
    }

    private function topic(string $slug, string $status = 'published'): GrammarTopic
    {
        return GrammarTopic::query()->create([
            'topic_id' => 'subject:grammar-lab:'.$slug,
            'slug' => $slug,
            'status' => $status,
            'title_ru' => 'Синтетическая тема '.$slug,
            'summary_ru' => 'Учебная фикстура',
            'aliases' => [],
            'payload' => [],
            'content_hash' => hash('sha256', $slug),
        ]);
    }

    private function history(): Crawler
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $response = $this->get(route('student.grammar-lab.history'))->assertOk();
            $journalQueries = array_values(array_filter(
                array_map(fn (array $query): string => strtolower($query['query']), DB::getQueryLog()),
                fn (string $sql): bool => str_contains($sql, 'grammar_topic_views') || str_contains($sql, 'grammar_bookmarks'),
            ));
            $this->assertNotEmpty($journalQueries);
            foreach ($journalQueries as $sql) {
                $this->assertStringStartsWith('select ', ltrim($sql));
            }

            return new Crawler($response->getContent());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function recentRows(Crawler $page): Crawler
    {
        return $page->filterXPath('//h2[normalize-space(.)="Недавние темы"]/following-sibling::ol[1]/li');
    }
}
