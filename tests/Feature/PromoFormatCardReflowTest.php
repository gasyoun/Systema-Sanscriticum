<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LandingPage;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PromoFormatCardReflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_format_card_lines_can_wrap_inside_the_guest_card(): void
    {
        $value = 'Возможность задать вопросы';
        $label = 'Самостоятельная практика';
        $landing = LandingPage::create([
            'title' => 'Описание учебного формата',
            'slug' => 'promo-card-wrap',
            'is_active' => true,
            'content' => [[
                'type' => 'format_block',
                'data' => ['items' => [['value' => $value, 'label' => $label]]],
            ]],
        ]);

        $response = $this->get('/'.$landing->slug)
            ->assertOk()
            ->assertSeeInOrder(['Формат обучения', $value, $label]);

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8"?>'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        foreach (['div' => $value, 'p' => $label] as $tag => $text) {
            $line = $xpath->query("//section//{$tag}[normalize-space(.) = '{$text}']")->item(0);
            $this->assertInstanceOf(DOMElement::class, $line);
            $classes = preg_split('/\s+/', trim($line->getAttribute('class')));
            $this->assertContains('max-w-full', $classes);
            $this->assertContains('break-words', $classes);
        }
    }

    public function test_partial_optional_format_rows_render_without_empty_cards(): void
    {
        $landing = LandingPage::create([
            'title' => 'Описание учебного формата',
            'slug' => 'promo-card-partial',
            'is_active' => true,
            'content' => [[
                'type' => 'format_block',
                'data' => [
                    'title' => 'Синтетический формат',
                    'items' => [
                        ['label' => 'Только название'],
                        ['value' => '0'],
                        ['value' => 'Полное значение', 'label' => 'Полная подпись'],
                        ['value' => ' ', 'label' => ''],
                        [],
                    ],
                ],
            ]],
        ]);
        $response = $this->get('/'.$landing->slug)->assertOk();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8"?>'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $section = $xpath->query('//section[.//h2[normalize-space(.)="Синтетический формат"]]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $section);
        $cards = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " max-w-[360px] ")]', $section);
        $this->assertSame(3, $cards->length);
        $actual = [];
        foreach ($cards as $card) {
            $actual[] = preg_replace('/\s+/u', ' ', trim($card->textContent));
        }
        $this->assertSame(['Только название', '0', 'Полное значение Полная подпись'], $actual);
    }

    public function test_empty_optional_format_rows_do_not_render_heading_only_section(): void
    {
        $landing = LandingPage::create([
            'title' => 'Описание учебного формата',
            'slug' => 'promo-card-empty',
            'is_active' => true,
            'content' => [[
                'type' => 'format_block',
                'data' => [
                    'title' => 'Синтетический пустой формат',
                    'items' => [['label' => null, 'value' => ' '], []],
                ],
            ]],
        ]);

        $this->get('/'.$landing->slug)->assertOk()->assertDontSee('Синтетический пустой формат');
    }
}
