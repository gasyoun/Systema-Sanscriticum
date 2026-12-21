<?php

declare(strict_types=1);

namespace Tests\Feature;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MarathonSkinCFaqDisclosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_later_consultation_faq_answers_have_one_native_disclosure_each(): void
    {
        config(['marathon_visual.variant' => 'c']);
        $response = $this->get(route('marathon.show'))->assertOk();

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8"?>'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        foreach (['faq-panel-1', 'faq-panel-4'] as $id) {
            $controls = $xpath->query("//summary[@aria-controls='{$id}']");
            $this->assertSame(1, $controls->length);
            $summary = $controls->item(0);
            $disclosure = $summary->parentNode;
            $this->assertInstanceOf(DOMElement::class, $disclosure);
            $this->assertSame('details', $disclosure->tagName);
            $this->assertSame('marathon-faq-skin-c', $disclosure->getAttribute('name'));
            $this->assertFalse($disclosure->hasAttribute('open'));
            $panel = $xpath->query("./div[@id='{$id}']", $disclosure)->item(0);
            $this->assertInstanceOf(DOMElement::class, $panel);
            $this->assertNotSame('', trim($panel->textContent));
            $this->assertFalse($panel->hasAttribute('x-cloak'));
            $this->assertSame(1, $xpath->query("//*[@id='{$id}']")->length);
        }
    }
}
