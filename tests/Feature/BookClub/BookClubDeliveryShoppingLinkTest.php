<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BookClubDeliveryShoppingLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['features.book_club_delivery' => true, 'features.book_club_shop' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Book::query()->update(['is_active' => false]);
    }

    public function test_delivery_does_not_link_to_empty_shop(): void
    {
        $this->get(route('book-club.shop'))->assertNotFound();
        $this->get(route('book-club.show'))
            ->assertOk()
            ->assertDontSee('href="'.route('book-club.shop').'"', false);
    }

    public function test_delivery_links_to_shop_for_active_book_even_when_stock_is_zero(): void
    {
        $this->addActiveBookOnBackorder();

        $this->get(route('book-club.show'))
            ->assertOk()
            ->assertSee('href="'.route('book-club.shop').'"', false);
        $this->get(route('book-club.shop'))
            ->assertOk()
            ->assertSee('Синтетическая учебная книга')
            ->assertSee('Под заказ 2–3 недели');
    }

    public function test_delivery_does_not_link_to_disabled_shop_even_with_active_book(): void
    {
        $this->addActiveBookOnBackorder();
        config(['features.book_club_shop' => false]);

        $this->get(route('book-club.shop'))->assertNotFound();
        $this->get(route('book-club.show'))
            ->assertOk()
            ->assertDontSee('href="'.route('book-club.shop').'"', false);
    }

    private function addActiveBookOnBackorder(): void
    {
        Book::query()->create([
            'title' => 'Синтетическая учебная книга',
            'slug' => 'synthetic-book-club-navigation',
            'price' => 100,
            'stock' => 0,
            'is_active' => true,
        ]);
    }
}
