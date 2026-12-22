<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;
use Illuminate\Support\Facades\DB;
use Symfony\Component\DomCrawler\Crawler;

final class GrammarLabCatalogProjectionTest extends GrammarLabTestCase
{
    public function test_catalog_projects_only_visible_topic_fields_without_loading_sources(): void
    {
        $this->enableLab();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create([
            'user_id' => $student->id,
            'grant_kind' => 'pilot',
            'starts_at' => now()->subHour(),
        ]);
        $this->actingAs($student);

        foreach (['', 'grade', 'synthetic-absent'] as $cluster) {
            $expected = GrammarTopic::query()
                ->where('status', 'published')
                ->when($cluster !== '', fn ($q) => $q->where('cluster', $cluster))
                ->orderBy('title_ru')
                ->get(['topic_id', 'slug', 'title_ru', 'summary_ru']);
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $response = $this->get(route('student.grammar-lab.index', $cluster === '' ? [] : ['cluster' => $cluster]))
                    ->assertOk();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            $topics = $response->viewData('topics');
            $this->assertSame(
                $expected->map(fn (GrammarTopic $topic) => $topic->getAttributes())->all(),
                $topics->map(fn (GrammarTopic $topic) => $topic->getAttributes())->all()
            );
            foreach ($topics as $topic) {
                $this->assertFalse($topic->relationLoaded('sources'));
                $this->assertSame(['topic_id', 'slug', 'title_ru', 'summary_ru'], array_keys($topic->getAttributes()));
                $crawler = new Crawler($response->getContent());
                $link = $crawler->filter('ul.space-y-3')->selectLink($topic->title_ru);
                $this->assertCount(1, $link);
                $this->assertSame(route('student.grammar-lab.show', $topic->slug), $link->attr('href'));
            }
            $this->assertFalse(collect($queries)->contains(fn (array $query) => str_contains(strtolower($query['query']), 'grammar_topic_sources')));
        }
    }
}
