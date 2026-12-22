<?php

declare(strict_types=1);

namespace Tests\Feature;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicHomeworkFaqVideoLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_homework_faq_video_is_named_by_its_visible_caption(): void
    {
        $this->assertGuest();

        $response = $this->get('/faq/dz')->assertOk();

        // Parse the HTML only: no video or other media bytes are fetched.
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new DOMXPath($document);

        $videos = $xpath->query('//figure/video[contains(@src, "/images/faq/dz-example-phone.mp4")]');
        $this->assertCount(1, $videos);
        $video = $videos->item(0);
        $this->assertInstanceOf(DOMElement::class, $video);
        $this->assertSame(asset('images/faq/dz-example-phone.mp4'), $video->getAttribute('src'));
        $this->assertTrue($video->hasAttribute('controls'));
        $this->assertTrue($video->hasAttribute('playsinline'));
        $this->assertSame('none', $video->getAttribute('preload'));

        $this->assertSame('homework-demo-video-caption', $video->getAttribute('aria-labelledby'));
        $captions = $xpath->query('//*[@id="homework-demo-video-caption"]');
        $this->assertCount(1, $captions);
        $caption = $captions->item(0);
        $this->assertInstanceOf(DOMElement::class, $caption);
        $this->assertSame('figcaption', $caption->tagName);
        $this->assertSame($video->parentNode, $caption->parentNode);
        $this->assertSame('Видео: заполняем форму с телефона', trim($caption->textContent));
    }
}
