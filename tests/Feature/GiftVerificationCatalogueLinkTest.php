<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class GiftVerificationCatalogueLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_gift_verification_names_the_catalogue_link_by_destination(): void
    {
        config(['features.gift_certificates' => true]);

        $response = $this->get(route('gift.verify', ['number' => 'GC-SYNTHETIC-FIXTURE']))
            ->assertOk()
            ->assertSeeText('Сертификат не найден');
        $page = new Crawler($response->getContent());
        $returnLink = $page->filter('main')->selectLink('К каталогу курсов');

        $this->assertCount(1, $returnLink);
        $href = $returnLink->attr('href');
        $this->assertSame(route('shop.index'), $href);
        $this->get($href)->assertOk()->assertSeeText('Курсы санскрита и хинди онлайн');
    }
}
