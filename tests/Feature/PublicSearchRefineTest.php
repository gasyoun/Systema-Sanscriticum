<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class PublicSearchRefineTest extends TestCase
{
    use RefreshDatabase;

    public function test_results_allow_native_refinement_with_current_query(): void
    {
        Teacher::create([
            'name' => 'Синтетический преподаватель',
            'page_enabled' => true,
            'page_slug' => 'search-refine-fixture',
            'page_role' => 'Синтетическая фонетика',
        ]);

        foreach ([
            ['/poisk/'.rawurlencode('фонетика'), 'фонетика'],
            ['/poisk/'.rawurlencode('несуществующая тема'), 'несуществующая тема'],
            ['/poisk?q='.rawurlencode('guṇa / गुण'), 'guṇa / गुण'],
        ] as [$path, $query]) {
            $response = $this->get($path)->assertOk();
            $page = new Crawler($response->getContent(), url($path));
            $form = $page->filter('main form[method="GET"][role="search"]');
            $this->assertCount(1, $form);
            $input = $form->filter('input[name="q"]');
            $this->assertSame($query, $input->attr('value'));
            $this->assertSame('Изменить запрос', $form->filter('label[for="search-results-q"]')->text());
            $submission = $form->filter('button[type="submit"]')->form(['q' => 'фонетика']);
            $this->get($submission->getUri())->assertStatus(301)
                ->assertRedirect('/poisk/'.rawurlencode('фонетика'));
        }

        $this->get('/poisk/'.rawurlencode('фонетика'))->assertOk()
            ->assertSeeText('Синтетический преподаватель');
    }
}
