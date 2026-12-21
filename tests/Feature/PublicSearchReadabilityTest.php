<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicSearchReadabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_metadata_uses_readable_text_on_dark_backgrounds(): void
    {
        Teacher::create([
            'name' => 'Тестовый преподаватель',
            'page_enabled' => true,
            'page_slug' => 'readability-fixture',
            'page_role' => 'Синтетическая фонетика',
        ]);

        $response = $this->get('/poisk/'.rawurlencode('фонетика'))->assertOk();
        $page = new Crawler($response->getContent());

        $this->assertSame('Найдено: 1', $page->filter('main > p.text-gray-400')->text());
        $this->assertSame('(1)', $page->filter('main h2 span.text-gray-400')->text());
        $this->assertSame(
            'Синтетическая фонетика',
            $page->filter('main a[href*="/prepodavately/readability-fixture"] span.text-slate-400')->text(),
        );
        $this->assertCount(1, $page->filter('footer > p.text-gray-400'));
    }
}
