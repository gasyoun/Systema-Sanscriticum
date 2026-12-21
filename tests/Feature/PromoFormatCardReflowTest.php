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
}
