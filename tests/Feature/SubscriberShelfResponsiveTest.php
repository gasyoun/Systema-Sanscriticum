<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SubscriberMagnet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SubscriberShelfResponsiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_subscriber_cards_can_shrink_to_the_grid_width(): void
    {
        Queue::fake();
        Mail::fake();
        config(['features.newsletter_subscribe' => true, 'features.cabinet_hybrid' => false]);
        SubscriberMagnet::create(['title' => 'Fixture PDF', 'url' => 'https://example.invalid/fixture.pdf', 'is_active' => true]);
        $user = User::factory()->create(['newsletter_subscribed_at' => now()]);

        $response = $this->actingAs($user)->get(route('student.dashboard'))->assertOk();
        $shelf = (new Crawler($response->getContent()))->filter('.subscriber-shelf');
        $this->assertStringContainsString('minmax(min(240px, 100%), 1fr)', $shelf->filter('div[style*="grid-template-columns"]')->attr('style'));
        $this->assertSame('https://example.invalid/fixture.pdf', $shelf->selectLink('Скачать / открыть')->attr('href'));
        Queue::assertNothingPushed();
    }
}
