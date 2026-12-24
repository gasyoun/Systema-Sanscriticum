<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicTeacherGuideMainLandmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_and_fallback_each_have_one_main_landmark(): void
    {
        Http::preventStrayRequests();
        view()->share('errors', new ViewErrorBag);
        $route = app('router')->getRoutes()->getByName('help.teacher');
        $this->assertSame('help/uchitelyu', $route->uri());
        $this->assertContains('GET', $route->methods());

        foreach (['<h1 id="fixture">Синтетический гид</h1><p>Учебная фикстура</p>', null] as $html) {
            // Render the actual view with invented content, without reading the guide file.
            $page = new Crawler(view('help.teacher', ['html' => $html])->render());
            $this->assertCount(1, $page->filter('main'));
            $main = $page->filter('main');
            $this->assertCount(1, $page->filter('h1'));
            $this->assertCount(1, $main->filter('h1'));
            $this->assertStringContainsString('Управляйте ботом записи', $main->text());
            $this->assertCount(0, $main->filter('header, nav, footer'));
            $this->assertGreaterThan(0, $page->filter('footer')->count());
            if ($html !== null) {
                $this->assertSame('Синтетический гид', $main->filter('h1#fixture')->text());
                $this->assertStringContainsString('Учебная фикстура', $main->text());
            } else {
                $this->assertStringContainsString('Руководство временно недоступно', $main->text());
                $this->assertCount(1, $main->filter('a[href="https://t.me/rusamskrtam"]'));
            }
        }
    }
}
