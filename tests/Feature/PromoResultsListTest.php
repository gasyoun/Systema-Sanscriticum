<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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

    public function test_results_numeric_icons_are_loaded_once_preserving_each_card_and_fallback(): void
    {
        Http::preventStrayRequests();
        Storage::fake('public');
        Storage::disk('public')->put('media/fixture-result.svg', 'synthetic image fixture', 'public');
        $id = DB::table('media')->insertGetId([
            'disk' => 'public', 'directory' => 'media', 'visibility' => 'public',
            'name' => 'fixture-result', 'path' => 'media/fixture-result.svg', 'ext' => 'svg',
        ]);
        $icons = [$id, str_pad((string) $id, 4, '0', STR_PAD_LEFT), $id.'e0', $id.'.0', $id + 0.5, 99999, null, 'promo/legacy-icon.svg', ''];

        $page = LandingPage::create([
            'title' => 'Синтетические результаты',
            'slug' => 'promo-results-icon-batch',
            'is_active' => true,
            'is_listed' => false,
            'content' => [[
                'type' => 'results_block',
                'data' => [
                    'title' => 'Синтетические иконки',
                    'items' => array_map(fn ($icon, $index) => ['title' => 'Карточка '.$index, 'icon' => $icon], $icons, array_keys($icons)),
                ],
            ]],
        ]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get(route('promo.show', $page->slug))->assertOk();
            $mediaQueries = collect(DB::getQueryLog())->filter(
                fn ($entry): bool => preg_match('/\bfrom\s+media\b/i', str_replace(['"', chr(96)], '', $entry['query'])) === 1,
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertCount(1, $mediaQueries);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8"?>'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $cards = $xpath->query("//section[.//h2[normalize-space(.) = 'Синтетические иконки']]//ol/li");
        $this->assertSame(count($icons), $cards->length);

        $mediaUrl = Storage::disk('public')->url('media/fixture-result.svg');
        foreach ([$mediaUrl, $mediaUrl, $mediaUrl, $mediaUrl, null, null, null, asset('storage/promo/legacy-icon.svg'), null] as $i => $expected) {
            $card = $cards->item($i);
            $this->assertSame('Карточка '.$i, trim($xpath->query('.//h3', $card)->item(0)->textContent));
            $this->assertSame($expected, $xpath->query("./div[@aria-hidden='true']/img", $card)->item(0)?->getAttribute('src'));
            $this->assertSame($expected === null ? 1 : 0, $xpath->query("./div[@aria-hidden='true']/svg", $card)->length);
        }
    }
}
