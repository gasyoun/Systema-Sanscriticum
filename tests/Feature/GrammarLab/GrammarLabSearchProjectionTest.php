<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use Illuminate\Support\Facades\DB;

final class GrammarLabSearchProjectionTest extends GrammarLabTestCase
{
    public function test_entitled_search_projects_only_the_fields_used_by_ranking_and_source_labels(): void
    {
        $this->enableLab();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create([
            'user_id' => $student->id,
            'grant_kind' => 'pilot',
        ]);
        $this->actingAs($student);

        foreach (['гуна', 'guṇa', 'गुण', 'guRa'] as $query) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $response = $this->getJson(route('student.grammar-lab.search', ['q' => $query, 'format' => 'json']))
                    ->assertOk()
                    ->assertJsonPath('results.0.slug', 'ablaut-grades')
                    ->assertJsonPath('results.0.title_ru', 'Три ступени чередования');
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            $this->assertContains('Whitney', $response->json('results.0.sources'));
            $this->assertContains('Зализняк', $response->json('results.0.sources'));
            $projections = [];
            foreach ($queries as $entry) {
                $sql = strtolower(str_replace(['`', '"'], '', (string) $entry['query']));
                if (preg_match('/select\s+(.+?)\s+from\s+(grammar_topics|grammar_topic_sources)\b/', $sql, $match)) {
                    $projections[$match[2]][] = array_map('trim', explode(',', $match[1]));
                }
            }

            $this->assertSame([['id', 'topic_id', 'slug', 'title_ru', 'summary_ru', 'cluster', 'aliases']], $projections['grammar_topics'] ?? []);
            $this->assertSame([['id', 'grammar_topic_id', 'family', 'anchor_type']], $projections['grammar_topic_sources'] ?? []);
        }
    }
}
