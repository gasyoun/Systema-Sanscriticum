<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicSearchLongQueryReflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_results_allow_long_tokens_to_wrap_without_changing_the_queries_or_links(): void
    {
        Http::preventStrayRequests();
        $matched = str_repeat('saṃskṛtapuruṣaprakṛti', 4);
        $empty = str_repeat('praśastadharmasaṃgraha', 4);
        $hint = 'Термин '.$matched;
        Teacher::create([
            'name' => 'Синтетический преподаватель',
            'page_enabled' => true,
            'page_slug' => 'long-query-reflow-fixture',
            'page_role' => $hint,
        ]);

        foreach ([$matched, $empty] as $query) {
            $response = $this->get('/poisk/'.rawurlencode($query))->assertOk();
            $page = new Crawler($response->getContent());
            $this->assertSame($query, $page->filter('main h1.wrap-anywhere span')->text());
            $this->assertSame($query, $page->filter('main input[name="q"]')->attr('value'));

            if ($query === $matched) {
                $card = $page->filter('main section a.wrap-anywhere');
                $this->assertSame('/prepodavately/long-query-reflow-fixture', $card->attr('href'));
                $this->assertSame($hint, $card->filter('span.text-xs')->text());
            } else {
                $message = $page->filter('main p.wrap-anywhere');
                $this->assertStringContainsString('По запросу «'.$empty.'» ничего не нашлось', $message->text());
                $this->assertSame(route('shop.index'), $page->selectLink('Смотреть все курсы')->attr('href'));
            }
        }
    }
}
