<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class UptimeMainLandmarkTest extends TestCase
{
    public function test_guest_help_instructions_are_in_one_main_landmark(): void
    {
        Http::preventStrayRequests();
        $response = $this->get('/uptime')->assertOk();
        $this->assertGuest();
        $page = new Crawler($response->getContent());

        $this->assertCount(1, $page->filter('main'));
        $this->assertCount(1, $page->filter('main h1'));
        $this->assertCount(5, $page->filter('main .card'));
        $this->assertCount(5, $page->filter('main .card h2'));
        $this->assertCount(1, $page->filter('.wrap > footer'));
        $this->assertCount(0, $page->filter('main footer'));
        $this->assertCount(1, $page->filter('main #auto-check #self-status'));
        $this->assertCount(1, $page->filter('main #copy-btn[hidden]'));
        $this->assertCount(1, $page->filter('main #copy-status[role=status]'));
    }
}
