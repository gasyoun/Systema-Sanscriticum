<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;
use Illuminate\Support\Facades\DB;

final class GrammarLabTopicSourceLoadingTest extends GrammarLabTestCase
{
    public function test_only_compare_loads_the_topic_source_rows(): void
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
        $topic = GrammarTopic::query()->where('topic_id', 'subject:grammar-lab:ablaut-grades')->firstOrFail();

        $queryCounts = [];
        foreach (['show', 'practice', 'compare'] as $page) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $response = $this->get(route('student.grammar-lab.'.$page, $topic->slug))->assertOk();
                $queries = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains(strtolower($query['query']), 'grammar_topic_sources'));
                $queryCounts[$page] = count($queries);
                if ($page === 'compare') {
                    $response->assertSee('whitney-sec:235-243')->assertSee('zalizniak-1975:three-grade-alternation');
                }
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }

        $this->assertSame(['show' => 0, 'practice' => 0, 'compare' => 1], $queryCounts);
    }
}
