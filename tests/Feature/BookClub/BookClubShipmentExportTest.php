<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use App\Models\Book;
use App\Models\BookClubOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Экспорт оплаченных заказов тремя когортами (RU/PVZ, заграница-Почта,
 * самовывоз) — CSV-мост оператору до API-интеграции.
 */
class BookClubShipmentExportTest extends TestCase
{
    use RefreshDatabase;

    private Book $book;

    private string $outDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book = Book::query()->where('slug', 'shkolnye-lekcii')->firstOrFail();
        $this->outDir = storage_path('app/testing-shipment-export');
        File::deleteDirectory($this->outDir);
    }

    private function order(array $overrides): BookClubOrder
    {
        return BookClubOrder::create(array_merge([
            'mode' => BookClubOrder::MODE_DELIVERY_ONLY,
            'status' => BookClubOrder::STATUS_PAID,
            'planeta_email' => 'backer@example.test',
            'planeta_order_number' => '20241121-0000001',
            'recipient_name' => 'Иванов Иван Иванович',
            'country_code' => 'RU',
            'city' => 'Москва',
            'postal_code' => '119019',
            'address_line' => 'Арбат, д. 1, кв. 1',
            'phone' => '+79001234567',
            'amount' => 300,
            'delivery_amount' => 300,
        ], $overrides));
    }

    /**
     * @return list<list<string>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        $this->assertIsResource($handle);

        $rows = [];
        try {
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    public function test_export_preserves_multiline_quoted_book_title_in_one_csv_field(): void
    {
        $title = "Том 1, \"Учебное издание\"\nВторая строка";
        $this->book->update(['title' => $title]);
        $order = $this->order([
            'mode' => BookClubOrder::MODE_PURCHASE,
            'book_id' => $this->book->id,
            'books_count' => 1,
        ]);

        $this->artisan('book-club:export-shipment', [
            '--country' => 'RU',
            '--out' => $this->outDir,
        ])->assertExitCode(0);

        $rows = $this->readCsv($this->outDir.'/yandex-ru.csv');
        $this->assertCount(2, $rows);
        [$header, $parcel] = $rows;
        $columns = array_flip($header);
        $this->assertCount(count($header), $parcel);
        $this->assertSame("BC-{$order->id}-1", $parcel[$columns['order_id']]);
        $this->assertSame($title, $parcel[$columns['item_name']]);
        $this->assertSame('1', $parcel[$columns['item_count']]);
    }

    public function test_export_keeps_postal_codes_as_text_in_both_delivery_cohorts(): void
    {
        $ruOrder = $this->order(['postal_code' => '012345']);
        $foreignOrder = $this->order([
            'country_code' => 'GB',
            'city' => 'Test City',
            'postal_code' => 'AB1 2CD',
            'address_line' => '1 Example Street',
        ]);

        $this->artisan('book-club:export-shipment', [
            '--out' => $this->outDir,
            '--sender-index' => '000123',
        ])->assertExitCode(0);

        $ru = $this->readCsv($this->outDir.'/yandex-ru.csv');
        $this->assertCount(2, $ru);
        $ruFields = array_combine($ru[0], $ru[1]);
        $this->assertSame("BC-{$ruOrder->id}-1", $ruFields['order_id']);
        $this->assertSame('012345', $ruFields['postal_code']);

        $post = $this->readCsv($this->outDir.'/pochta-abroad.csv');
        $this->assertCount(2, $post);
        $postFields = array_combine($post[0], $post[1]);
        $this->assertSame("BC-{$foreignOrder->id}-1", $postFields['ORDERNUM']);
        $this->assertSame('GB, Test City, AB1 2CD, 1 Example Street', $postFields['ADDRESSLINE']);
        $this->assertSame('000123', $postFields['INDEXFROM']);
    }

    public function test_export_splits_paid_orders_into_three_cohorts(): void
    {
        $pvz = $this->order([
            'address_line' => 'ПВЗ Яндекс Доставки (№pvz-9): Москва, ул. Тверская, д. 1',
            'postal_code' => null,
        ]);
        $purchase = $this->order([
            'mode' => BookClubOrder::MODE_PURCHASE,
            'book_id' => $this->book->id,
            'books_count' => 3,
            'amount' => 3600,
            'delivery_amount' => 600,
            'address_line' => 'Москва, ул. Ленина, д. 2',
        ]);
        $abroad = $this->order([
            'mode' => BookClubOrder::MODE_PURCHASE,
            'book_id' => $this->book->id,
            'books_count' => 1,
            'country_code' => 'LV',
            'city' => 'Рига',
            'postal_code' => 'LV-1050',
            'address_line' => 'Brivibas iela 1',
            'amount' => 6100,
            'delivery_amount' => 5100,
        ]);
        $pickup = $this->order([
            'mode' => BookClubOrder::MODE_PICKUP,
            'book_id' => $this->book->id,
            'books_count' => 1,
            'country_code' => null,
            'city' => null,
            'postal_code' => null,
            'address_line' => null,
            'amount' => 1000,
            'delivery_amount' => 0,
        ]);
        // Не оплачено — в выгрузку не попадает.
        $this->order(['status' => BookClubOrder::STATUS_PENDING]);

        $this->artisan('book-club:export-shipment', [
            '--out' => $this->outDir,
            '--sender-index' => '119019',
        ])->assertExitCode(0);

        // RU (Яндекс): ПВЗ-строка + две посылки на 3 книги (2+1).
        $ru = $this->readCsv($this->outDir.'/yandex-ru.csv');
        $this->assertSame('order_id', $ru[0][0]);
        $this->assertCount(4, $ru); // заголовок + 1 + 2
        $this->assertSame("BC-{$pvz->id}-1", $ru[1][0]);
        $this->assertSame('pvz-9', $ru[1][6]);
        $this->assertSame('Москва, ул. Тверская, д. 1', $ru[1][7]);
        $this->assertSame("BC-{$purchase->id}-1", $ru[2][0]);
        $this->assertSame('2', $ru[2][8]);
        $this->assertSame("BC-{$purchase->id}-2", $ru[3][0]);
        $this->assertSame('1', $ru[3][8]);
        $this->assertSame('2', $ru[3][10]);

        // Заграница (Почта): официальные заголовки, MAILTYPE/INDEXFROM проставлены.
        $post = $this->readCsv($this->outDir.'/pochta-abroad.csv');
        $headers = array_flip($post[0]);
        $this->assertArrayHasKey('ADDRESSLINE', $headers);
        $this->assertCount(2, $post);
        $this->assertStringContainsString('LV', $post[1][$headers['ADDRESSLINE']]);
        $this->assertStringContainsString('Рига', $post[1][$headers['ADDRESSLINE']]);
        $this->assertSame('47', (string) $post[1][$headers['MAILTYPE']]);
        $this->assertSame('119019', (string) $post[1][$headers['INDEXFROM']]);
        $this->assertSame("BC-{$abroad->id}-1", $post[1][$headers['ORDERNUM']]);

        // Самовывоз: только pickup-заказ.
        $pickupRows = $this->readCsv($this->outDir.'/pickup.csv');
        $this->assertCount(2, $pickupRows);
        $this->assertSame((string) $pickup->id, $pickupRows[1][0]);
    }
}
