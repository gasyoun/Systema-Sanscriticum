<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class TransliterateResultStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_converter_entries_render_one_named_status_for_the_outputs(): void
    {
        Http::preventStrayRequests();
        config(['features.hub_transliterate' => true]);

        foreach (['/sanskritorium', '/transliterate'] as $path) {
            $response = $this->get($path)->assertOk();
            $page = new Crawler($response->getContent());
            $input = $page->filter('#hub-transliterate-input');
            $this->assertCount(1, $input);
            $result = $page->filter('#hub-result-deva');
            $this->assertCount(1, $result);

            $status = $page->filter('[role="status"][aria-label="Результаты транслитерации"]');
            $this->assertCount(1, $status);
            $this->assertSame('true', $status->attr('aria-atomic'));
            $this->assertCount(0, $status->filter('#hub-transliterate-input'));
            foreach (['hub-result-deva', 'hub-result-iast', 'hub-result-slp1'] as $id) {
                $this->assertCount(1, $status->filter('#'.$id));
            }
        }
    }
}
