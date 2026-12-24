<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\DictionaryWordResource;
use App\Models\Dictionary;
use App\Models\DictionaryWord;
use App\Models\User;
use App\Support\Roles;
use Filament\Facades\Filament;
use Filament\Livewire\GlobalSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class DictionaryWordGlobalSearchTitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_header_search_shows_distinct_headwords_on_the_original_result_links(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $dictionary = Dictionary::create(['name' => 'Проверочный словарь', 'is_active' => true]);
        $query = 'значение для проверки названий';
        $expected = [];
        foreach ([
            ['rāma', ['iast' => 'rāma', 'devanagari' => 'राम', 'cyrillic' => 'рама']],
            ['अग्नि', ['devanagari' => 'अग्नि']],
            ['дхарма', ['cyrillic' => 'дхарма']],
            ['fixture-headword-missing', ['slug' => 'fixture-headword-missing']],
        ] as $i => [$label, $spelling]) {
            $word = DictionaryWord::create($spelling + [
                'dictionary_id' => $dictionary->id,
                'slug' => 'fixture-global-dictionary-word-'.$i,
                'translation' => $query,
            ]);
            $expected[DictionaryWordResource::getUrl('edit', ['record' => $word], panel: 'admin')] = $label;
        }
        DictionaryWord::create([
            'dictionary_id' => $dictionary->id,
            'slug' => 'fixture-student-unmatched-word',
            'iast' => 'padma',
            'translation' => 'Другое синтетическое значение',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => Roles::SUPER_ADMIN]));
        $this->get(DictionaryWordResource::getUrl('index'))->assertOk()
            ->assertSee('fi-global-search', false);

        $component = Livewire::test(GlobalSearch::class)->set('search', $query);
        $dom = new Crawler($component->html());
        $links = $dom->filter('a.fi-global-search-result-link');
        $this->assertCount(count($expected), $links);
        $actual = [];
        $links->each(function (Crawler $link) use (&$actual): void {
            $actual[$link->attr('href')] = $link->filter('h4')->text();
        });
        ksort($expected);
        ksort($actual);
        $this->assertSame(array_keys($expected), array_keys($actual));
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertSame($expected, $actual);
    }
}
