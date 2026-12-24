<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Services\GrammarLab\GrammarRecommender;
use Illuminate\Support\Facades\DB;

final class GrammarRecommenderProjectionTest extends GrammarLabTestCase
{
    public function test_catalog_recommendation_projects_only_fields_used_by_the_rules(): void
    {
        $this->enableLab();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create([
            'user_id' => $student->id,
            'grant_kind' => 'pilot',
        ]);
        $this->actingAs($student);

        $expected = app(GrammarRecommender::class)->next($student);
        $this->assertNotNull($expected);
        $this->assertSame('next_band', $expected['rule']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $response = $this->get(route('student.grammar-lab.index'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame($expected, $response->viewData('recommendation'));
        $response->assertSeeText($expected['title_ru'])
            ->assertSeeText($expected['reason']);

        $projections = [];
        foreach ($queries as $entry) {
            $sql = strtolower(str_replace(['`', '"'], '', (string) $entry['query']));
            if (preg_match('/select\s+(.+?)\s+from\s+grammar_topics\b.*order by\s+topic_id\s+asc/', $sql, $match)) {
                $projections[] = array_map('trim', explode(',', $match[1]));
            }
        }

        $this->assertSame([['topic_id', 'slug', 'title_ru', 'difficulty', 'prerequisites']], $projections);
    }
}
