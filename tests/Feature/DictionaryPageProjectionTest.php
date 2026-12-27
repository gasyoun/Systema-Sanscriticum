<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DictionaryPageProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_dictionary_hub_projects_only_card_fields_and_preserves_filters_and_pagination(): void
    {
        $dictA = Dictionary::create(['name' => 'Synthetic dictionary A', 'is_active' => true]);
        $dictB = Dictionary::create(['name' => 'Synthetic dictionary B', 'is_active' => true]);
        $hidden = Dictionary::create(['name' => 'Synthetic inactive dictionary', 'is_active' => false]);
        $translation = str_repeat('synthetic translation ', 1500);
        $now = now();

        $rows = [];
        for ($i = 1; $i <= 68; $i++) {
            $suffix = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $rows[] = [
                'dictionary_id' => $i <= 65 ? $dictA->id : $dictB->id,
                'slug' => 'fixture-word-'.$suffix,
                'iast' => 'syntheticword'.(($i >= 60 && $i <= 62) ? '060' : $suffix),
                'devanagari' => 'क',
                'cyrillic' => 'тест-'.$suffix,
                'translation' => $translation,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $rows[] = [
            'dictionary_id' => $hidden->id,
            'slug' => 'fixture-hidden',
            'iast' => 'synthetic-hidden-word',
            'devanagari' => null,
            'cyrillic' => null,
            'translation' => $translation,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $rows[] = [
            'dictionary_id' => $dictA->id,
            'slug' => null,
            'iast' => 'synthetic-null-slug-word',
            'devanagari' => null,
            'cyrillic' => null,
            'translation' => $translation,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        // Direct synthetic rows avoid auto-generating the intentionally null slug.
        foreach (array_chunk($rows, 20) as $chunk) {
            DB::table('dictionary_words')->insert($chunk);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get('/slovar')->assertOk();
            $queries = collect(DB::getQueryLog())->pluck('query')->map(
                fn (string $sql) => strtolower(str_replace(['"', '`'], '', $sql))
            )->filter(
                fn (string $sql) => str_contains($sql, 'from dictionary_words')
                    && str_contains($sql, 'order by iast')
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('order by iast asc, id asc', $queries->first());
        $this->assertStringContainsString(
            'select id, dictionary_id, slug, iast, devanagari, cyrillic from dictionary_words',
            $queries->first(),
        );

        $words = $response->viewData('words');
        $this->assertSame(68, $words->total());
        $this->assertCount(60, $words->items());
        $expectedFields = ['id', 'dictionary_id', 'slug', 'iast', 'devanagari', 'cyrillic'];
        foreach ($words->items() as $word) {
            $this->assertSame($expectedFields, array_keys($word->getAttributes()));
        }
        $this->assertSame('fixture-word-001', $words->items()[0]->slug);
        $this->assertSame('fixture-word-060', $words->items()[59]->slug);
        $response->assertSee('syntheticword001')
            ->assertSee('/slovar/fixture-word-001', false)
            ->assertSee('/slovar/fixture-word-060', false)
            ->assertDontSee('synthetic-hidden-word')
            ->assertDontSee('synthetic-null-slug-word');

        $filtered = $this->get('/slovar?dict='.$dictA->id.'&page=2')->assertOk();
        $filteredWords = $filtered->viewData('words');
        $this->assertSame(65, $filteredWords->total());
        $this->assertSame(2, $filteredWords->currentPage());
        $this->assertSame(
            ['fixture-word-061', 'fixture-word-062', 'fixture-word-063', 'fixture-word-064', 'fixture-word-065'],
            $filteredWords->getCollection()->pluck('slug')->all(),
        );
        $this->assertSame($dictA->id, $filtered->viewData('activeDictionary')->id);

        $inactive = $this->get('/slovar?dict='.$hidden->id)->assertOk();
        $this->assertNull($inactive->viewData('activeDictionary'));
        $this->assertSame(68, $inactive->viewData('words')->total());

        // The large translation still exists in the underlying synthetic row.
        // No word detail page or external glossary lookup is needed here.
        $this->assertSame($translation, DB::table('dictionary_words')->where('slug', 'fixture-word-001')->value('translation'));
    }
}
