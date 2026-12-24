<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class UptimeSelfStatusWithoutJavascriptTest extends TestCase
{
    public function test_public_page_open_result_is_available_in_the_original_html(): void
    {
        Http::preventStrayRequests();
        $response = $this->get('/uptime')->assertOk();
        $this->assertGuest();

        $page = new Crawler($response->getContent());
        $result = $page->filter('#auto-check');
        $this->assertCount(1, $result);
        $this->assertSame('Эта страница открылась', $result->text(), 'The local page result must be present in the raw HTML.');
        $this->assertSame('Эта страница открылась', $result->filter('#self-status')->text());

        $this->assertSame(
            'https://samskrte.ru/login',
            $page->selectLink('Открыть вход /login')->attr('href'),
        );
        $this->assertSame(
            'https://gasyoun.github.io/Systema-Sanscriticum/uptime/',
            $page->selectLink('зеркало на GitHub')->attr('href'),
        );
        $this->assertCount(1, $page->filter('#copy-btn[hidden]'));
    }
}
