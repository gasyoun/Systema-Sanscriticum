<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use App\Models\Book;
use App\Models\BookClubOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Виджет ПВЗ Яндекс Доставки в чекауте магазина (/knizhny-klub/kupit):
 * выбор пункта на карте отдаёт delivery_pvz_id + полный адрес, индекс
 * виджет не отдаёт — заказ обязан проходить без postal_code.
 * Вынесено из BookClubShopTest (token-size-gate, лимит 20 000 Б/файл).
 */
class BookClubPvzWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        config(['features.book_club_shop' => true]);

        $book = Book::query()->where('slug', 'shkolnye-lekcii')->firstOrFail();
        $book->update(['stock' => 10]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'buyer@example.test',
            'name' => 'Иван',
            'surname' => 'Иванов',
            'phone' => '+79001234567',
            'fulfillment' => 'purchase',
            'books_count' => 1,
            'recipient_name' => 'Иванов Иван Иванович',
            'country_code' => 'RU',
            'city' => 'Москва',
            'postal_code' => '119019',
            'address_line' => 'Арбат, д. 1, кв. 1',
        ], $overrides);
    }

    public function test_rf_pvz_without_postal_code_succeeds_and_marks_address(): void
    {
        Http::fake(['*' => Http::response([
            'Data' => ['paymentLink' => 'https://pay.tochka/bookshop', 'paymentLinkId' => 'pl_bookshop'],
        ], 200)]);

        $this->post(route('book-club.shop.submit'), $this->payload([
            'postal_code' => '',
            'delivery_pvz_id' => 'pvz-12345',
            'address_line' => 'Москва, ул. Тверская, д. 1',
        ]))->assertRedirect('https://pay.tochka/bookshop');

        $order = BookClubOrder::query()->firstOrFail();
        $this->assertNull($order->postal_code);
        $this->assertSame('ПВЗ Яндекс Доставки (№pvz-12345): Москва, ул. Тверская, д. 1', $order->address_line);
    }

    public function test_shop_form_renders_yandex_pvz_widget(): void
    {
        $this->get(route('book-club.shop'))
            ->assertOk()
            ->assertSee('delivery-widget')
            ->assertSee('widget-pvz.dostavka.yandex.net/widget.js?v=2', false)
            ->assertSee('YaNddWidgetPointSelected', false)
            ->assertSee('__pvzSync', false);
    }
}
