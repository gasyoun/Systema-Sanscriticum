<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SrsPublicFallbackIndexabilityTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('legacySlugs')]
    public function test_generated_fallback_links_open_but_are_not_indexed(?string $slug): void
    {
        Http::preventStrayRequests();
        $deck = $this->makeDeck('Синтетическая колода', $slug);
        $url = route('srs.deck', ['slug' => 'id-'.$deck->id]);
        $this->assertFalse($deck->isSeoIndexable());

        $this->get('/koloda/yazyk/hindi')
            ->assertOk()
            ->assertSee('href="'.$url.'"', false);

        $page = $this->get($url)->assertOk()->assertSeeText($deck->name);
        $head = (new Crawler($page->getContent()))->filter('head');

        $this->assertSame($url, $head->filter('link[rel="canonical"]')->attr('href'));
        $this->assertSame(['noindex, follow'], $head->filter('meta[name="robots"]')->each(
            fn (Crawler $meta) => $meta->attr('content'),
        ));
    }

    /** @return array<string,array{?string}> */
    public static function legacySlugs(): array
    {
        return ['missing slug' => [null], 'empty slug' => ['']];
    }

    public function test_named_deck_indexability_is_unchanged(): void
    {
        Http::preventStrayRequests();
        $deck = $this->makeDeck('Синтетические глаголы', 'fixture-verbs');
        $level = $this->makeDeck('Level 2', 'fixture-level-2', $deck->noteType);
        $this->assertTrue($deck->isSeoIndexable());
        $this->assertFalse($level->isSeoIndexable());

        $this->get('/koloda/fixture-verbs')
            ->assertOk()
            ->assertSee('<title>Колода «Синтетические глаголы» |', false)
            ->assertDontSee('noindex, follow');
        $this->get('/koloda/fixture-level-2')
            ->assertOk()
            ->assertSee('name="robots" content="noindex, follow"', false);
    }

    private function makeDeck(string $name, ?string $slug, ?SrsNoteType $type = null): SrsDeck
    {
        $type ??= SrsNoteType::create([
            'key' => 'fixture_hindi',
            'name' => 'Fixture',
            'language' => 'hi',
            'fields' => ['iast', 'translation'],
        ]);

        $deck = SrsDeck::create([
            'note_type_id' => $type->id,
            'name' => $name,
            'slug' => $slug,
            'language' => 'hi',
            'visibility' => 'system',
        ]);
        $deck->cards()->create([
            'direction' => 'front_back',
            'fields' => ['iast' => 'fixture', 'translation' => 'фикстура'],
        ]);

        return $deck;
    }
}
