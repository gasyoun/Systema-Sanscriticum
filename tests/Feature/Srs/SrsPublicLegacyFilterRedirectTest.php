<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SrsPublicLegacyFilterRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['srs.enabled' => true]);
    }

    public function test_legacy_hindi_language_link_keeps_only_the_selected_difficulty(): void
    {
        $this->makeDeck('fixture-hindi-beginner', 'hi');
        $this->makeDeck('fixture-hindi-intermediate', 'hi', difficulty: 'intermediate');
        $this->makeDeck('fixture-sanskrit-beginner', 'sa');

        $url = '/koloda/yazyk/hindi?difficulty=beginner';

        $this->get('/koloda?lang=hi&topic=unknown&difficulty=beginner&utm_source=fixture')
            ->assertStatus(301)
            ->assertRedirect($url);

        $this->get($url)
            ->assertOk()
            ->assertSee('/koloda/fixture-hindi-beginner')
            ->assertDontSee('/koloda/fixture-hindi-intermediate')
            ->assertDontSee('/koloda/fixture-sanskrit-beginner')
            ->assertSee('<link rel="canonical" href="'.url('/koloda/yazyk/hindi').'">', false);
    }

    public function test_legacy_all_languages_link_keeps_all_three_taxonomy_filters(): void
    {
        $this->makeDeck('fixture-hindi-roots', 'hi');
        $this->makeDeck('fixture-sanskrit-roots', 'sa');
        $this->makeDeck('fixture-hindi-lexicon', 'hi', topic: 'lexicon');
        $this->makeDeck('fixture-sanskrit-medium', 'sa', sizeTier: 'medium');
        $this->makeDeck('fixture-hindi-advanced', 'hi', difficulty: 'advanced');

        $filters = 'topic=roots&size=small&difficulty=beginner';
        $url = '/koloda/yazyk/vse?'.$filters;

        $this->get('/koloda?lang=all&'.$filters)
            ->assertStatus(301)
            ->assertRedirect($url);

        $this->get($url)
            ->assertOk()
            ->assertSee('/koloda/fixture-hindi-roots')
            ->assertSee('/koloda/fixture-sanskrit-roots')
            ->assertDontSee('/koloda/fixture-hindi-lexicon')
            ->assertDontSee('/koloda/fixture-sanskrit-medium')
            ->assertDontSee('/koloda/fixture-hindi-advanced');
    }

    public function test_legacy_sanskrit_link_preserves_the_filter_and_unfiltered_links_keep_bare_paths(): void
    {
        $this->get('/koloda?lang=sa&difficulty=advanced')
            ->assertStatus(301)
            ->assertRedirect('/koloda?difficulty=advanced');

        foreach (['sa' => '/koloda', 'hi' => '/koloda/yazyk/hindi', 'all' => '/koloda/yazyk/vse'] as $lang => $url) {
            $this->get('/koloda?lang='.$lang)->assertStatus(301)->assertRedirect($url);
        }
    }

    public function test_malformed_legacy_language_falls_back_without_losing_valid_taxonomy(): void
    {
        Http::preventStrayRequests();
        foreach (['lang%5B%5D=hi', 'lang%5Bkey%5D=hi', 'lang=unknown'] as $lang) {
            $this->get('/koloda?'.$lang.'&difficulty=beginner&topic=unknown')
                ->assertStatus(301)
                ->assertRedirect('/koloda?difficulty=beginner');
        }
        $this->get('/koloda?lang=HI&difficulty=beginner')
            ->assertStatus(301)
            ->assertRedirect('/koloda/yazyk/hindi?difficulty=beginner');
        $this->get('/koloda?lang=all&topic=roots&size=small&difficulty=beginner')
            ->assertStatus(301)
            ->assertRedirect('/koloda/yazyk/vse?topic=roots&size=small&difficulty=beginner');
    }

    private function makeDeck(
        string $slug,
        string $language,
        string $difficulty = 'beginner',
        string $topic = 'roots',
        string $sizeTier = 'small',
    ): void {
        $noteType = SrsNoteType::firstOrCreate(
            ['key' => 'redirect_fixture_'.$language],
            ['name' => 'Fixture', 'language' => $language, 'fields' => ['iast', 'translation']],
        );

        $deck = SrsDeck::create([
            'note_type_id' => $noteType->id,
            'name' => $slug,
            'slug' => $slug,
            'language' => $language,
            'visibility' => 'system',
            'difficulty' => $difficulty,
            'topic' => $topic,
            'size_tier' => $sizeTier,
        ]);
        $deck->cards()->create([
            'direction' => 'front_back',
            'fields' => ['iast' => 'fixture', 'translation' => 'fixture'],
        ]);
    }
}
