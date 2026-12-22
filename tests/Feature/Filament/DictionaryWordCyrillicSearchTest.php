<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\DictionaryWordResource;
use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DictionaryWordCyrillicSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_dictionary_list_finds_cyrillic_headwords_within_the_selected_dictionary(): void
    {
        Http::preventStrayRequests();
        $first = Dictionary::query()->create(['name' => 'Учебный словарь Альфа', 'is_active' => true]);
        $second = Dictionary::query()->create(['name' => 'Учебный словарь Бета', 'is_active' => true]);
        foreach ([[$first, 'a', 'Альфа'], [$second, 'b', 'Бета']] as [$dictionary, $slug, $meaning]) {
            DictionaryWord::query()->create([
                'dictionary_id' => $dictionary->id,
                'slug' => 'fixture-cyrillic-'.$slug,
                'cyrillic' => 'дхарма',
                'translation' => 'Учебное значение '.$meaning,
            ]);
        }
        DictionaryWord::query()->create([
            'dictionary_id' => $first->id,
            'slug' => 'fixture-agni',
            'iast' => 'agni',
            'devanagari' => 'अग्नि',
            'translation' => 'Учебное значение: огонь',
        ]);

        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $url = DictionaryWordResource::getUrl('index');
        $search = ['tableSearch' => 'дхарма'];
        $filter = ['tableFilters' => ['dictionary_id' => ['value' => (string) $first->id]]];

        $this->get($url.'?'.http_build_query($search))->assertOk()
            ->assertSeeText('Кириллица')
            ->assertSeeText('дхарма')
            ->assertSeeText('Учебное значение Альфа')
            ->assertSeeText('Учебное значение Бета');
        $this->get($url.'?'.http_build_query($search + $filter))->assertOk()
            ->assertSeeText('Учебное значение Альфа')
            ->assertDontSeeText('Учебное значение Бета');

        foreach (['agni', 'अग्नि', 'огонь'] as $term) {
            $this->get($url.'?'.http_build_query(['tableSearch' => $term] + $filter))->assertOk()
                ->assertSeeText('Учебное значение: огонь')
                ->assertDontSeeText('Учебное значение Альфа');
        }
    }

    public function test_dictionary_word_table_reads_names_without_dictionary_payloads(): void
    {
        Http::preventStrayRequests();
        foreach (['Альфа', 'Бета'] as $name) {
            $dictionary = Dictionary::create([
                'name' => 'Учебный словарь '.$name,
                'description' => str_repeat('x', 8192),
                'is_active' => true,
            ]);
            DictionaryWord::create([
                'dictionary_id' => $dictionary->id,
                'slug' => 'fixture-'.$dictionary->id,
                'iast' => 'agni',
                'translation' => 'Учебное значение '.$name,
            ]);
        }
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->get(DictionaryWordResource::getUrl('index'))->assertOk()
                ->assertSeeText('Учебный словарь Альфа')
                ->assertSeeText('Учебный словарь Бета')
                ->assertSeeText('Учебное значение Альфа')
                ->assertSeeText('Учебное значение Бета');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $related = collect($queries)->map(fn (array $row) => strtolower(str_replace(['"', chr(96)], '', $row['query'])))
            ->filter(fn (string $sql) => str_contains($sql, 'from dictionaries where dictionaries.id in'));
        $this->assertNotEmpty($related->all());
        $this->assertTrue($related->contains(fn (string $sql) => str_starts_with($sql, 'select id, name from dictionaries') || str_starts_with($sql, 'select dictionaries.id, dictionaries.name from dictionaries')));
        $this->assertFalse($related->contains(fn (string $sql) => str_starts_with($sql, 'select * from dictionaries')));
    }
}
