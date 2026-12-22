<?php

declare(strict_types=1);

namespace Tests\Feature\Srs;

use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicDeckEmptyFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_filtered_empty_results_are_distinct_from_empty_catalogue(): void
    {
        config(['srs.enabled' => true]);
        $this->get('/koloda')->assertOk()->assertSee('Колоды скоро появятся.');

        foreach (['sa' => '/koloda', 'hi' => '/koloda/yazyk/hindi'] as $lang => $path) {
            $note = SrsNoteType::create([
                'key' => 'fixture-'.$lang, 'name' => 'Fixture', 'language' => $lang,
                'fields' => ['iast', 'translation'],
            ]);
            $deck = SrsDeck::create([
                'note_type_id' => $note->id, 'name' => 'Fixture deck '.$lang,
                'slug' => 'fixture-'.$lang, 'language' => $lang,
                'visibility' => 'system', 'topic' => 'lexicon',
            ]);
            $this->get($path)->assertOk()->assertSee($deck->name);
            $filtered = $this->get($path.'?topic=roots')->assertOk()
                ->assertDontSee($deck->name)
                ->assertSee('По выбранным фильтрам колоды не найдены.')
                ->assertDontSee('Колоды скоро появятся.');
            $form = (new Crawler($filtered->getContent()))->filter('[data-testid="srs-taxonomy-filters"]');
            $this->assertSame(url($path), $form->selectLink('Сбросить')->attr('href'));
        }
    }
}
