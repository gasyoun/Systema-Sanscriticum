<?php

declare(strict_types=1);

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PublicPaymentHelpMainLandmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_informational_payment_help_has_one_main_landmark_for_guests(): void
    {
        Http::preventStrayRequests();
        config([
            'analytics.metrika.enabled' => false,
            'social.phone' => null,
            'social.email' => null,
        ]);
        Cache::put('blog_analytics_default', ['yandex_id' => null, 'vk_id' => null], 300);

        $this->assertGuest();
        foreach ([false, true] as $hybrid) {
            config(['features.cabinet_hybrid' => $hybrid]);
            $response = $this->get(route('faq.payment'))->assertOk();
            $document = new DOMDocument;
            $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);

            $this->assertSame(1, $xpath->query('//main')->length);
            $this->assertSame(1, $xpath->query('//main//h1[normalize-space(.)="Оплата курса"]')->length);
            $this->assertSame(3, $xpath->query('//main//h2')->length);
            $this->assertSame(4, $xpath->query('//main//ol/li')->length);
            $this->assertSame(1, $xpath->query('//header[not(ancestor::main)]')->length);
            $this->assertSame(1, $xpath->query('//footer[not(ancestor::main)]')->length);
            $this->assertSame(0, $xpath->query('//main//form')->length);
        }
    }
}
