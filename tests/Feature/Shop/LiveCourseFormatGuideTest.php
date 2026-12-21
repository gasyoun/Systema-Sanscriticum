<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveCourseFormatGuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_open_ongoing_courses_or_enrollment_from_the_format_guide(): void
    {
        $response = $this->get('/online')->assertOk();

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        $guide = $xpath->query('//*[@data-analytics="price-ladder-narrative"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $guide);

        $live = $xpath->query('.//a[normalize-space(.)="Живые курсы"]', $guide)->item(0);
        $this->assertInstanceOf(DOMElement::class, $live);
        $this->assertSame(url('/online/format/live'), $live->getAttribute('href'));

        $enrolling = $xpath->query('following-sibling::a[1]', $live)->item(0);
        $this->assertInstanceOf(DOMElement::class, $enrolling);
        $this->assertSame('Набор и донабор', trim($enrolling->textContent));
        $this->assertSame(url('/online/format/enrolling'), $enrolling->getAttribute('href'));

        $recorded = $xpath->query('.//a[normalize-space(.)="Курсы в записи"]', $guide)->item(0);
        $this->assertInstanceOf(DOMElement::class, $recorded);
        $this->assertSame(url('/online/format/recorded'), $recorded->getAttribute('href'));

        foreach (['live' => $live, 'enrolling' => $enrolling, 'recorded' => $recorded] as $format => $link) {
            $this->get($link->getAttribute('href'))
                ->assertOk()
                ->assertViewHas('initialFormat', $format);
        }
    }
}
