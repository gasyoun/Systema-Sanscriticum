<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PromoProgramNoJsTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_program_modules_are_available_in_initial_html(): void
    {
        Http::preventStrayRequests();
        LandingPage::create([
            'title' => 'Учебная программа',
            'slug' => 'program-no-js-fixture',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'program_block',
                'data' => [
                    'title' => 'Учебные модули',
                    'modules' => array_map(fn ($n) => [
                        'module_title' => 'Модуль '.$n,
                        'module_content' => '<p>Материал '.$n.'</p>',
                    ], [1, 2, 3]),
                ],
            ]],
        ]);
        $response = $this->get('/program-no-js-fixture')->assertOk()->assertViewIs('promo.show');
        $page = new Crawler($response->getContent());
        $section = $page->filterXPath('//section[@x-data="{ activeModule: 0 }"]');
        $this->assertCount(1, $section);
        $panels = $section->filterXPath('.//div[@x-show and @x-collapse]');
        $this->assertCount(3, $panels);
        foreach ($panels as $index => $node) {
            $panel = new Crawler($node);
            $this->assertNull($panel->attr('x-cloak'));
            $this->assertSame('activeModule === '.$index, $panel->attr('x-show'));
            $this->assertStringContainsString('Материал '.($index + 1), $panel->text());
        }
        $this->assertCount(3, $section->filterXPath('.//button[@disabled and @type="button" and @*[name()="x-bind:disabled"]="false"]'));
    }
}
