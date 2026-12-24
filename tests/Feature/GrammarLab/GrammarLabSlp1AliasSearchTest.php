<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use App\Models\GrammarTopic;

class GrammarLabSlp1AliasSearchTest extends GrammarLabTestCase
{
    public function test_slp1_alias_matches_keep_case_without_changing_other_scripts_or_free_text(): void
    {
        $this->enableLab();
        $user = $this->student();
        GrammarLabEntitlement::query()->create(['user_id' => $user->id, 'grant_kind' => 'pilot']);

        foreach ([
            ['a-unaspirated', ['slp1' => ['qara'], 'iast' => ['ḍara']], 'Первый пример'],
            ['z-aspirated', ['slp1' => ['Qara'], 'iast' => ['ḍhara']], 'Второй пример'],
            ['control', ['slp1' => ['vfdDi'], 'ru' => ['вриддхи'], 'iast' => ['vṛddhi'], 'deva' => ['वृद्धि']], 'Иллюстрация'],
            ['plain-iast', ['slp1' => ['sanDi'], 'iast' => ['sandhi']], 'Четвёртый пример'],
        ] as [$slug, $aliases, $summary]) {
            GrammarTopic::query()->create([
                'topic_id' => 'subject:grammar-lab:'.$slug,
                'slug' => $slug,
                'status' => 'published',
                'title_ru' => 'Синтетическая тема '.$slug,
                'summary_ru' => $summary,
                'aliases' => $aliases,
                'payload' => [],
                'content_hash' => hash('sha256', $slug),
            ]);
        }

        $this->actingAs($user);
        $search = fn (string $query): array => $this->getJson(
            '/dvaram/grammar-lab/search?'.http_build_query(['q' => $query, 'format' => 'json']),
        )->assertOk()->json('results');

        $aspirated = $search('Qara');
        $this->assertSame(['z-aspirated', 'a-unaspirated'], array_column($aspirated, 'slug'));
        $this->assertGreaterThan($aspirated[1]['score'], $aspirated[0]['score']);

        $unaspirated = $search('qara');
        $this->assertSame(['a-unaspirated', 'z-aspirated'], array_column($unaspirated, 'slug'));
        $this->assertGreaterThan($unaspirated[1]['score'], $unaspirated[0]['score']);

        $this->assertSame(['z-aspirated'], array_column($search('Qa'), 'slug'));
        $this->assertSame(['a-unaspirated'], array_column($search('qa'), 'slug'));

        foreach (['ВРИДДХИ', "VR\u{0323}DDHI", 'वृद्धि', 'vfdDi', 'ИЛЛЮСТРАЦИЯ'] as $query) {
            $this->assertSame(['control'], array_column($search($query), 'slug'), $query);
        }
        foreach (['sandhi', 'SANDHI'] as $query) {
            $this->assertSame(['plain-iast'], array_column($search($query), 'slug'), $query);
        }
    }
}
