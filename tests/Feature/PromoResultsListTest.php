<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PromoResultsListTest extends TestCase
{
    use RefreshDatabase;

    public function test_results_are_a_guest_list_with_decorative_numbers_and_icons_hidden_from_assistive_technology(): void
    {
        $landing = LandingPage::create([
            'title' => 'Проверка результатов',
            'slug' => 'promo-results-list',
            'is_active' => true,
            'content' => [[
                'type' => 'results_block',
                'data' => [
                    'title' => 'Результаты занятий',
                    'items' => [
                        ['title' => 'Читать фразу', 'description' => 'Различать знакомые слова.', 'is_wide' => true],
                        ['title' => 'Находить пример'],
                    ],
                ],
            ]],
        ]);

        $response = $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSeeInOrder(['Результаты занятий', 'Читать фразу', 'Различать знакомые слова.', 'Находить пример']);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8"?>'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        $lists = $xpath->query("//section[.//h2[normalize-space(.) = 'Результаты занятий']]//ol[@role='list']");
        $this->assertSame(1, $lists->length);
        $cards = $xpath->query('./li', $lists->item(0));
        $this->assertSame(2, $cards->length);

        foreach ($cards as $index => $card) {
            $number = $xpath->query("./span[@aria-hidden='true']", $card)->item(0);
            $this->assertNotNull($number);
            $this->assertSame(sprintf('%02d', $index + 1), trim($number->textContent));
            $this->assertSame(1, $xpath->query("./div[@aria-hidden='true']/svg", $card)->length);
        }

        $this->assertStringContainsString('lg:col-span-2', $cards->item(0)->getAttribute('class'));
    }
}
