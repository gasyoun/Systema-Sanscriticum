<?php

declare(strict_types=1);

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PublicTrustMoatBreadcrumbSemanticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_breadcrumb_names_its_navigation_and_marks_the_current_page(): void
    {
        Http::preventStrayRequests();
        config(['analytics.metrika.enabled' => false, 'social.phone' => null, 'social.email' => null]);
        Cache::put('blog_analytics_default', ['yandex_id' => null, 'vk_id' => null], 300);

        $this->assertGuest();
        $response = $this->get(route('trust-moat'))->assertOk();

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $breadcrumbs = $xpath->query('//nav[not(ancestor::header) and span[normalize-space(.)="Почему проверяет человек"]]');

        $this->assertSame(1, $breadcrumbs->length);
        $breadcrumb = $breadcrumbs->item(0);
        $this->assertSame('Хлебные крошки', $breadcrumb->getAttribute('aria-label'));
        $current = $xpath->query('.//*[@aria-current="page"]', $breadcrumb);
        $this->assertSame(1, $current->length);
        $this->assertSame('Почему проверяет человек', trim($current->item(0)->textContent));
        $this->assertSame('span', $current->item(0)->nodeName);
        $links = $xpath->query('.//a', $breadcrumb);
        $this->assertSame(1, $links->length);
        $this->assertSame('Главная', trim($links->item(0)->textContent));
        $this->assertSame(rtrim(url('/'), '/'), rtrim($links->item(0)->getAttribute('href'), '/'));
    }
}
