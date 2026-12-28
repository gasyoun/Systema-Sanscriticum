<?php

declare(strict_types=1);

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PublicInformationalOpenGraphTest extends TestCase
{
    use RefreshDatabase;

    private function prepareGuest(): void
    {
        Http::preventStrayRequests();
        config(['analytics.metrika.enabled' => false, 'social.phone' => null, 'social.email' => null]);
        Cache::put('blog_analytics_default', ['yandex_id' => null, 'vk_id' => null], 300);
        $this->assertGuest();
    }

    /**
     * @return array<string, string>
     */
    private function readHead(string $path): array
    {
        $url = 'http://fixture.invalid'.$path;
        $response = $this->get($url)->assertOk();
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        $head = [];

        foreach ([
            'title' => '//head/title',
            'description' => '//head/meta[@name="description"]',
            'ogTitle' => '//head/meta[@property="og:title"]',
            'ogDescription' => '//head/meta[@property="og:description"]',
            'ogType' => '//head/meta[@property="og:type"]',
            'ogUrl' => '//head/meta[@property="og:url"]',
            'ogImage' => '//head/meta[@property="og:image"]',
            'canonical' => '//head/link[@rel="canonical"]',
        ] as $key => $query) {
            $nodes = $xpath->query($query);
            $this->assertSame(1, $nodes->length, $key.' must be unique');
            $node = $nodes->item(0);
            $head[$key] = match ($key) {
                'title' => trim($node->textContent),
                'canonical' => $node->getAttribute('href'),
                default => $node->getAttribute('content'),
            };
        }

        $this->assertSame($url, $head['ogUrl']);
        $this->assertSame($url, $head['canonical']);
        $this->assertSame(asset('images/og-main-preview.jpg'), $head['ogImage']);

        return $head;
    }

    public function test_public_guides_use_their_own_title_and_description_for_open_graph(): void
    {
        $this->prepareGuest();
        // Exercise the real child templates without reading guide documents.
        Route::middleware('web')->get('/synthetic-public/help-cabinet', static fn () => view('help.cabinet-guide', [
            'html' => null, 'botPathLine' => null,
        ]));
        Route::middleware('web')->get('/synthetic-public/help-teacher', static fn () => view('help.teacher', [
            'html' => null,
        ]));

        $cabinet = $this->readHead('/synthetic-public/help-cabinet');
        $teacher = $this->readHead('/synthetic-public/help-teacher');

        $this->assertNotSame($cabinet['title'], $teacher['title']);
        $this->assertNotSame($cabinet['description'], $teacher['description']);
        foreach ([$cabinet, $teacher] as $guide) {
            $this->assertNotSame('', $guide['title']);
            $this->assertNotSame('', $guide['description']);
            $this->assertSame($guide['title'], $guide['ogTitle']);
            $this->assertSame($guide['description'], $guide['ogDescription']);
            $this->assertSame('website', $guide['ogType']);
        }
    }

    public function test_article_layout_keeps_explicit_overrides_and_uses_page_metadata_by_default(): void
    {
        $this->prepareGuest();
        Route::middleware('web')->get('/synthetic-public/explicit-og', static fn () => Blade::render(<<<'BLADE'
@extends('layouts.articles')
@section('title', 'Синтетический заголовок')
@section('meta_description', 'Синтетическое описание')
@section('og_type', 'article')
@section('og_title', 'Особый заголовок')
@section('og_description', 'Особое описание')
@section('content')
<h1>Синтетическая страница</h1>
@endsection
BLADE
        ));
        Route::middleware('web')->get('/synthetic-public/default-og', static fn () => Blade::render(<<<'BLADE'
@extends('layouts.articles')
@section('title', 'Синтетический заголовок')
@section('meta_description', 'Синтетическое описание')
@section('content')
<h1>Синтетическая страница</h1>
@endsection
BLADE
        ));

        $explicit = $this->readHead('/synthetic-public/explicit-og');
        $this->assertSame('Особый заголовок', $explicit['ogTitle']);
        $this->assertSame('Особое описание', $explicit['ogDescription']);
        $this->assertSame('article', $explicit['ogType']);

        $generic = $this->readHead('/synthetic-public/default-og');
        $this->assertSame('Синтетический заголовок', $generic['ogTitle']);
        $this->assertSame('Синтетическое описание', $generic['ogDescription']);
        $this->assertSame('website', $generic['ogType']);
        $this->assertSame($explicit['title'], $generic['title']);
        $this->assertSame($explicit['description'], $generic['description']);
    }
}
