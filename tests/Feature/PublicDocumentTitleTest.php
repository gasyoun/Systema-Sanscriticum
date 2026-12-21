<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicDocumentTitleTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_guide_uses_its_pdf_title_in_page_and_footer(): void
    {
        $slug = 'rukovodstvo-studenta';
        $title = 'Как пользоваться кабинетом';
        $url = route('docs.show', $slug);
        $html = $this->get($url)->assertOk()->getContent();
        $page = new Crawler($html);

        $this->assertSame($title, $page->filter('h1')->text());
        $this->assertSame($title, $page->filter('footer a[href="'.$url.'"]')->text());
    }
}
