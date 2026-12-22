<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicHomeworkFaqStatusTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_homework_statuses_are_row_headers(): void
    {
        Http::preventStrayRequests();
        $response = $this->get('/faq/dz')->assertOk();
        $page = new Crawler($response->getContent());
        $table = $page->filter('table')->reduce(fn (Crawler $table) => $table->filter('caption')->count() > 0 && $table->filter('caption')->text() === 'Статусы домашних заданий');
        $this->assertCount(1, $table);
        $this->assertSame(['Черновик', 'На проверке', 'На доработку', 'Принято'], $table->filter('th[scope="row"]')->each(fn (Crawler $header) => $header->text()));
        $this->assertCount(4, $table->filter('td'));
    }
}
