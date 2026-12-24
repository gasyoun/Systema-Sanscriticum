<?php

declare(strict_types=1);

namespace Tests\Feature;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use Tests\TestCase;

class PlacementQuizMarkupTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_page_keeps_the_quiz_store_url_inside_the_alpine_expression(): void
    {
        config(['features.f2_placement_quiz' => true]);

        $html = $this->get(route('placement.quiz.show'))->assertOk()->getContent();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $quiz = $xpath->query('//*[@data-analytics="placement-quiz"]//*[@x-data]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $quiz);

        $data = $quiz->getAttribute('x-data');
        $this->assertStringContainsString('fetch('.Js::from(route('placement.quiz.store'))->toHtml().',', $data);
        $this->assertStringContainsString('this.saving = false;', $data);
        $this->assertStringEndsWith('}', trim($data));
    }
}
