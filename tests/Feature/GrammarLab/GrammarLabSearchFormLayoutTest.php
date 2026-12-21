<?php

declare(strict_types=1);

namespace Tests\Feature\GrammarLab;

use App\Models\GrammarLabEntitlement;
use Symfony\Component\DomCrawler\Crawler;

class GrammarLabSearchFormLayoutTest extends GrammarLabTestCase
{
    public function test_search_form_reserves_space_for_its_submit_button(): void
    {
        $this->enableLab();
        $this->importFixture();
        $student = $this->student();
        GrammarLabEntitlement::create(['user_id' => $student->id, 'grant_kind' => 'pilot']);

        $response = $this->actingAs($student)->get(route('student.grammar-lab.search'))->assertOk();
        $page = new Crawler($response->getContent(), route('student.grammar-lab.search'));
        $form = $page->filter('form[role="search"]');
        $this->assertCount(1, $form->filter('input[type="search"].min-w-0'));
        $button = $form->filter('button[type="submit"].shrink-0');
        $this->assertCount(1, $button);
        $this->assertSame('Найти', $button->text());

        $this->get($button->form(['q' => 'гуна'])->getUri())
            ->assertOk()
            ->assertSeeText('Три ступени чередования');
    }
}
