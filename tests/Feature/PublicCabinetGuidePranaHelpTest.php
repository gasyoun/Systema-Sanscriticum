<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicCabinetGuidePranaHelpTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_guide_labels_prana_help_as_available_after_sign_in(): void
    {
        $response = $this->get(route('help.cabinet-guide'))->assertOk();
        $page = new Crawler($response->getContent());
        $link = $page->selectLink('Подробнее после входа');
        $this->assertCount(1, $link);
        $this->assertSame('https://samskrte.ru/help/prana-balance', $link->attr('href'));

        $this->get(route('help.prana-balance'))
            ->assertStatus(302)
            ->assertRedirect(route('login'));
    }
}
