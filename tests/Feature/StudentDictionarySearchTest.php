<?php

namespace Tests\Feature;

use App\Livewire\StudentDictionary;
use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

/**
 * Covers App\Livewire\StudentDictionary search after the FULLTEXT refactor.
 *
 * NOTE: the test DB is SQLite (phpunit.xml), which has no FULLTEXT support, so
 * these tests exercise the LIKE fallback branch of applySearch(). The MySQL
 * MATCH ... AGAINST branch (mb_strlen >= 3 && driver === 'mysql') is NOT
 * reachable here and must be validated on staging against real MySQL — see
 * handoff H859.
 */
class StudentDictionarySearchTest extends TestCase
{
    use RefreshDatabase;

    private ?Dictionary $dictionary = null;

    private function word(array $attributes): DictionaryWord
    {
        $this->dictionary ??= Dictionary::create(['name' => 'Тестовый словарь', 'is_active' => true]);

        return DictionaryWord::create(array_merge([
            'dictionary_id' => $this->dictionary->id,
            'devanagari' => 'धर्म',
            'iast' => 'dharma',
            'cyrillic' => 'дхарма',
            'translation' => 'закон, долг, порядок',
        ], $attributes));
    }

    public function test_search_matches_by_iast_and_excludes_others(): void
    {
        $this->word(['iast' => 'dharma', 'translation' => 'закон']);
        $this->word(['iast' => 'artha', 'devanagari' => 'अर्थ', 'cyrillic' => 'артха', 'translation' => 'цель, польза']);

        Livewire::test(StudentDictionary::class)
            ->set('search', 'dharma')
            ->assertSee('закон')
            ->assertDontSee('цель, польза');
    }

    public function test_short_query_still_matches_via_substring_fallback(): void
    {
        // Two-character query — below MySQL's default min token size; the LIKE
        // fallback must still find it as a substring.
        $this->word(['iast' => 'dharma', 'translation' => 'закон']);

        Livewire::test(StudentDictionary::class)
            ->set('search', 'ha')
            ->assertSee('закон');
    }

    public function test_search_matches_by_translation_substring(): void
    {
        $this->word(['iast' => 'dharma', 'translation' => 'закон, долг, порядок']);

        Livewire::test(StudentDictionary::class)
            ->set('search', 'долг')
            ->assertSee('dharma');
    }

    public function test_search_treats_percent_underscore_and_escape_character_literally(): void
    {
        $this->word(['iast' => 'agnixḥ', 'translation' => 'огонь']);
        $this->word(['iast' => 'agni_ḥ', 'translation' => 'литерал']);
        $this->word(['iast' => 'soma', 'translation' => 'скидка 50%']);
        $this->word(['iast' => 'vāyu', 'translation' => 'ветер!']);

        $dictionary = Livewire::test(StudentDictionary::class);
        foreach (['%' => 'soma', '_' => 'agni_ḥ', '!' => 'vāyu', 'agni_ḥ' => 'agni_ḥ', '50%' => 'soma'] as $term => $iast) {
            $dictionary->set('search', $term)
                ->assertViewHas('words', fn ($words) => collect($words->items())->pluck('iast')->all() === [$iast]);
        }
    }

    public function test_cyrillic_only_search_results_expose_their_exact_headwords_for_copy(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        $first = $this->word(['devanagari' => null, 'iast' => null, 'cyrillic' => 'дикша', 'translation' => 'Учебное значение А']);
        $second = $this->word(['devanagari' => null, 'iast' => null, 'cyrillic' => 'дикшита', 'translation' => 'Учебное значение Б']);
        $other = $this->word(['cyrillic' => 'дхарма', 'translation' => 'Другое слово']);

        $dictionary = Livewire::actingAs(User::factory()->create())->test(StudentDictionary::class)
            ->set('search', 'дикш')
            ->assertViewHas('words', fn ($words) => collect($words->items())->pluck('id')->sort()->values()->all() === [$first->id, $second->id]);
        $dom = new Crawler($dictionary->html());
        foreach ([$first, $second] as $word) {
            $row = $dom->filter('#data-'.$word->id);
            $this->assertCount(1, $row);
            $raw = $row->filter('.d-raw-cyrillic');
            $this->assertCount(1, $raw);
            $this->assertSame($word->cyrillic, $raw->text());
            $this->assertStringContainsString('дикш', $row->filter('.d-cyrillic')->text());
        }
        $this->assertCount(0, $dom->filter('#data-'.$other->id));
    }

    public function test_empty_search_returns_all_words(): void
    {
        $this->word(['iast' => 'dharma', 'translation' => 'закон']);
        $this->word(['iast' => 'artha', 'devanagari' => 'अर्थ', 'cyrillic' => 'артха', 'translation' => 'цель']);

        Livewire::test(StudentDictionary::class)
            ->set('search', '')
            ->assertSee('dharma')
            ->assertSee('artha');
    }
}
