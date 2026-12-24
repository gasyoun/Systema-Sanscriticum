<?php

declare(strict_types=1);

namespace Tests\Feature\VisualDcs;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class VisualDcsEmptyPreviewContrastTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_catalog_uses_the_color_of_each_surface(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        config(['features.visualdcs_verb' => true]);
        $preview = $this->get('/visualdcs/verb/preview')->assertOk();
        $student = $this->actingAs(User::factory()->create())->get('/dvaram/visualdcs/verb')->assertOk();
        foreach ([[$preview, 'text-slate-300'], [$student, 'text-gray-600']] as [$response, $color]) {
            $page = new Crawler($response->getContent());
            $empty = $page->filterXPath('//p[normalize-space(.)="Каталог пуст — релиз еще не импортирован."]');
            $this->assertCount(1, $empty);
            $this->assertContains($color, explode(' ', $empty->attr('class')));
        }
    }
}
