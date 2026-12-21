<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicSearchSubmitTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_search_has_a_visible_submit_control_and_a_no_script_fallback(): void
    {
        $response = $this->get('/poisk')->assertOk();
        $page = new Crawler($response->getContent(), url('/poisk'));
        $form = $page->filter('main form[method="GET"]');
        $this->assertCount(1, $form->filter('input[name="q"][enterkeyhint="search"]'));
        $button = $form->filter('button[type="submit"]');
        $this->assertCount(1, $button);
        $this->assertSame('Найти', $button->text());

        $submission = $button->form(['q' => 'йога']);
        $this->get($submission->getUri())
            ->assertStatus(301)
            ->assertRedirect('/poisk/'.rawurlencode('йога'));

        $this->get('/poisk/'.rawurlencode('йога'))
            ->assertOk()
            ->assertSeeText('Поиск: йога');
    }
}
