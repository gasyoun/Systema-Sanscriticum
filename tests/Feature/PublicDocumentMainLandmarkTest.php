<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicDocumentMainLandmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_document_has_one_main_landmark_with_its_pdf_controls(): void
    {
        Http::preventStrayRequests();
        $previousPublic = public_path();
        $public = sys_get_temp_dir().'/systema-public-document-'.Str::uuid();
        $slug = 'synthetic-landmark-document';

        try {
            File::ensureDirectoryExists($public.'/docs', 0700);
            File::put($public.'/docs/'.$slug.'.pdf', "%PDF-1.4\n%%EOF\n");
            $this->app->usePublicPath($public);

            $response = $this->get(route('docs.show', $slug))->assertOk();
            $html = new Crawler($response->getContent());
            $main = $html->filter('main');
            $this->assertCount(1, $main);
            $this->assertSame('Synthetic Landmark Document', $main->filter('h1')->text());

            $pdf = asset('docs/'.$slug.'.pdf');
            $frame = $main->filter('iframe');
            $this->assertSame($pdf, $frame->attr('src'));
            $this->assertSame('Synthetic Landmark Document', $frame->attr('title'));
            $this->assertSame($pdf, $main->filter('a[download]')->attr('href'));
            $this->assertSame($pdf, $main->filter('a[target="_blank"][rel="noopener"]')->attr('href'));
            $this->assertCount(1, $html->filter('footer'));
            $this->assertCount(0, $main->filter('footer'));
        } finally {
            $this->app->usePublicPath($previousPublic);
            File::deleteDirectory($public);
        }
    }
}
