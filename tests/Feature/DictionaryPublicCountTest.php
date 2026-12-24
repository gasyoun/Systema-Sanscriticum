<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dictionary;
use App\Models\DictionaryWord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DictionaryPublicCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_dictionary_counts_match_public_rows_and_filters(): void
    {
        $a = Dictionary::create(['name' => 'Fixture A', 'is_active' => true]);
        $b = Dictionary::create(['name' => 'Fixture B', 'is_active' => true]);
        $hidden = Dictionary::create(['name' => 'Hidden Fixture', 'is_active' => false]);
        DictionaryWord::create(['dictionary_id' => $a->id, 'iast' => 'yoga', 'translation' => 'fixture visible']);
        DictionaryWord::create(['dictionary_id' => $hidden->id, 'iast' => 'dharma', 'translation' => 'fixture hidden']);
        foreach ([$a, $a, $b] as $dict) {
            $word = DictionaryWord::create(['dictionary_id' => $dict->id, 'translation' => 'no headword']);
            $this->assertNull($word->slug);
        }

        foreach (['/slovar' => 1, '/slovar?dict='.$a->id => 1, '/slovar?dict='.$b->id => 0] as $url => $total) {
            $response = $this->get($url)->assertOk()->assertDontSee('Hidden Fixture')->assertDontSee('no headword');
            $this->assertSame([$a->id => 1, $b->id => 0], $response->viewData('dictionaries')->pluck('words_count', 'id')->all());
            $this->assertSame($total, $response->viewData('words')->total());
        }
    }
}
