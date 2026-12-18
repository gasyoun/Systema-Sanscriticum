<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class PublicHeaderLoginNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_desktop_and_mobile_links_target_login_not_the_catalog(): void
    {
        $response = $this->get('/')->assertOk();
        $header = (new Crawler($response->getContent()))->filter('header');

        $this->assertSame(
            [route('login'), route('login')],
            $header->selectLink('Войти')->each(fn (Crawler $link): string => $link->attr('href')),
        );
        $this->assertSame(
            [route('shop.index'), route('shop.index')],
            $header->selectLink('Все курсы')->each(fn (Crawler $link): string => $link->attr('href')),
        );
    }

    public function test_signed_in_desktop_and_mobile_links_still_target_the_dashboard(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/')->assertOk();
        $header = (new Crawler($response->getContent()))->filter('header');

        $this->assertCount(0, $header->selectLink('Войти'));
        $this->assertSame(route('student.dashboard'), $header->selectLink('Кабинет')->attr('href'));
        $this->assertSame(route('student.dashboard'), $header->selectLink('Личный кабинет')->attr('href'));
    }
}
