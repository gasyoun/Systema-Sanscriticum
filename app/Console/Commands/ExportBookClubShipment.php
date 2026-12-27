<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BookClubOrder;
use App\Support\FormulaGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Выгрузка оплаченных заказов «Книжного клуба» тремя когортами для оператора:
 *  - RU: CSV под массовый импорт Яндекс Доставки (кабинет/шаблон XLSX Олега:
 *    order_id, направление-ПВЗ, получатель, грузоместа, товары);
 *  - abroad: CSV в формате официальной загрузки Почты России
 *    (otpravka_sample.xls, заголовки 1-в-1);
 *  - pickup: список самовывоза для записи на Арбате.
 *
 * Одна строка = одна посылка (оплата доставки считается посылками по 1–2 книги):
 * purchase режется на ceil(books/2) строк, delivery_only — одна строка на заказ.
 * Статус заказов не меняется; треки оператор возвращает и ставит в Filament
 * (письмо покупателю уходит из существующего shipped-mechanism).
 */
class ExportBookClubShipment extends Command
{
    protected $signature = 'book-club:export-shipment
        {--country=all : RU|abroad|pickup|all}
        {--status=paid : статус заказов в выгрузку}
        {--out= : каталог (по умолчанию storage/app/book-club-exports/<дата>)}
        {--sender-index= : индекс отправителя для Почты (INDEXFROM)}
        {--mail-type=47 : MAILTYPE Почты России (47 = Посылка 1-го класса)}
        {--weight-kg-per-book=1.0 : вес книги, кг (факт из паспорта тиража)}';

    protected $description = 'Экспорт оплаченных заказов Книжного клуба когортами RU/abroad/pickup в CSV для оператора доставки';

    /**
     * Заголовки официальной загрузки Почты России (otpravka_sample.xls, лист 1).
     *
     * @var list<string>
     */
    private const POST_HEADERS = [
        'ADDRESSLINE', 'ADRESAT', 'MASS', 'VALUE', 'PAYMENT', 'COMMENT', 'ORDERNUM',
        'TELADDRESS', 'MAILTYPE', 'MAILCATEGORY', 'INDEXFROM', 'VLENGTH', 'VWIDTH',
        'VHEIGHT', 'VOLUME', 'FRAGILE', 'ENVELOPETYPE', 'NOTIFICATIONTYPE', 'COURIER',
        'SMSNOTICERECIPIENT', 'WOMAILRANK', 'PAYMENTMETHOD', 'NOTICEPAYMENTMETHOD',
        'COMPLETENESSCHECKING', 'NORETURN', 'VSD', 'TRANSPORTMODE', 'EASYRETURN',
        'BRANCHNAME', 'GROUPREFERENCE ', 'ID_PO', 'PREPOSTALPREPARATION', 'DELIVERYPOINT',
        'DIMENSIONTYPE', 'SHELFLIFEDAYS', 'WITHOUTOPENING', 'CONTENTSCHECKING',
        'SENDERCOMMENT', 'TRANSPORTTYPE', 'FARMA', 'PREPAYMENT_RETURN', 'WITHDISCOUNT',
        'UNLOADING', 'THERMALMODE',
    ];

    public function handle(): int
    {
        $country = (string) $this->option('country');
        $status = (string) $this->option('status');
        if (! in_array($country, ['RU', 'abroad', 'pickup', 'all'], true)) {
            $this->error('--country: RU|abroad|pickup|all');

            return self::INVALID;
        }

        $outDir = (string) $this->option('out') ?: storage_path(
            'app/book-club-exports/'.now()->format('Y-m-d_His')
        );
        File::ensureDirectoryExists($outDir);

        $base = BookClubOrder::query()
            ->where('status', $status)
            ->whereNotNull('address_line')
            ->with('book', 'user')
            ->orderBy('id');

        $counts = [];

        if ($country === 'all' || $country === 'RU') {
            $orders = (clone $base)
                ->where('country_code', 'RU')
                ->whereIn('mode', [BookClubOrder::MODE_DELIVERY_ONLY, BookClubOrder::MODE_PURCHASE])
                ->get();
            $path = $outDir.'/yandex-ru.csv';
            $this->writeRows($path, $this->yandexHeader(), $this->yandexRows($orders));
            $counts['yandex-ru'] = $path;
        }

        if ($country === 'all' || $country === 'abroad') {
            $orders = (clone $base)
                ->where('country_code', '!=', 'RU')
                ->whereIn('mode', [BookClubOrder::MODE_DELIVERY_ONLY, BookClubOrder::MODE_PURCHASE])
                ->get();
            $path = $outDir.'/pochta-abroad.csv';
            $this->writeRows($path, self::POST_HEADERS, $this->postRows($orders));
            $counts['pochta-abroad'] = $path;
        }

        if ($country === 'all' || $country === 'pickup') {
            $orders = BookClubOrder::query()
                ->where('status', $status)
                ->where('mode', BookClubOrder::MODE_PICKUP)
                ->with('book', 'user')
                ->orderBy('id')
                ->get();
            $path = $outDir.'/pickup.csv';
            $this->writeRows($path, $this->pickupHeader(), $this->pickupRows($orders));
            $counts['pickup'] = $path;
        }

        $this->info('Экспорт завершён (статусы заказов не изменены):');
        foreach ($counts as $name => $path) {
            $this->line("- {$name}: {$path}");
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function yandexHeader(): array
    {
        return [
            'order_id', 'recipient_name', 'phone', 'email', 'city', 'postal_code',
            'pvz_id', 'address_line', 'books_in_parcel', 'parcel_index', 'parcels_total',
            'weight_kg', 'item_name', 'item_count', 'unit_price_rub',
        ];
    }

    /**
     * @param  iterable<BookClubOrder>  $orders
     * @return list<array<int, mixed>>
     */
    private function yandexRows(iterable $orders): array
    {
        $rows = [];
        $perBook = (float) $this->option('weight-kg-per-book');

        foreach ($orders as $order) {
            [$pvzId, $address] = $this->parsePvz((string) $order->address_line);
            $totalBooks = $order->mode === BookClubOrder::MODE_PURCHASE
                ? max(1, (int) ($order->books_count ?? 1))
                : 2; // delivery_only: посылка до 2 книг, точное число — по fulfillment_list
            $parcels = $order->mode === BookClubOrder::MODE_PURCHASE
                ? (int) ceil($totalBooks / 2)
                : 1;
            $title = $order->book?->title ?? 'Книги по кампании planeta 219924';

            for ($i = 1; $i <= $parcels; $i++) {
                $inParcel = $order->mode === BookClubOrder::MODE_PURCHASE
                    ? min(2, $totalBooks - ($i - 1) * 2)
                    : $totalBooks;

                $rows[] = [
                    "BC-{$order->id}-{$i}",
                    $order->recipient_name,
                    $order->phone ?? $order->user?->phone,
                    $order->user?->email ?? $order->planeta_email,
                    $order->city,
                    $order->postal_code,
                    $pvzId,
                    $address,
                    $inParcel,
                    $i,
                    $parcels,
                    round($inParcel * $perBook, 2),
                    $title,
                    $inParcel,
                    $order->book?->price,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  iterable<BookClubOrder>  $orders
     * @return list<array<int, mixed>>
     */
    private function postRows(iterable $orders): array
    {
        $rows = [];
        $perBook = (float) $this->option('weight-kg-per-book');
        $senderIndex = (string) $this->option('sender-index');
        $mailType = (string) $this->option('mail-type');

        foreach ($orders as $order) {
            $books = $order->mode === BookClubOrder::MODE_PURCHASE
                ? max(1, (int) ($order->books_count ?? 1))
                : 2;
            $parcels = $order->mode === BookClubOrder::MODE_PURCHASE
                ? (int) ceil($books / 2)
                : 1;
            $country = $order->country_name ?: $order->country_code;
            $address = trim(implode(', ', array_filter([
                $country, $order->city, $order->postal_code, $order->address_line,
            ])));

            for ($i = 1; $i <= $parcels; $i++) {
                $inParcel = $order->mode === BookClubOrder::MODE_PURCHASE
                    ? min(2, $books - ($i - 1) * 2)
                    : $books;
                $row = array_fill(0, count(self::POST_HEADERS), '');
                $byHeader = array_flip(self::POST_HEADERS);
                $row[$byHeader['ADDRESSLINE']] = $address;
                $row[$byHeader['ADRESAT']] = $order->recipient_name;
                $row[$byHeader['MASS']] = round($inParcel * $perBook, 2);
                $row[$byHeader['VALUE']] = $order->book
                    ? round($inParcel * (float) $order->book->price, 2)
                    : '';
                $row[$byHeader['COMMENT']] = 'Книжный клуб, planeta 219924';
                $row[$byHeader['ORDERNUM']] = "BC-{$order->id}-{$i}";
                $row[$byHeader['TELADDRESS']] = $order->phone ?? $order->user?->phone;
                $row[$byHeader['MAILTYPE']] = $mailType;
                $row[$byHeader['INDEXFROM']] = $senderIndex;
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function pickupHeader(): array
    {
        return [
            'order_id', 'recipient_name', 'phone', 'email', 'books_count',
            'planeta_email', 'planeta_order_number', 'created_at',
        ];
    }

    /**
     * @param  iterable<BookClubOrder>  $orders
     * @return list<array<int, mixed>>
     */
    private function pickupRows(iterable $orders): array
    {
        $rows = [];
        foreach ($orders as $order) {
            $rows[] = [
                $order->id,
                $order->recipient_name,
                $order->phone ?? $order->user?->phone,
                $order->user?->email ?? $order->planeta_email,
                $order->books_count,
                $order->planeta_email,
                $order->planeta_order_number,
                $order->created_at?->toDateTimeString(),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<int, mixed>>  $rows
     */
    private function writeRows(string $path, array $header, array $rows): void
    {
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, $header);
        foreach ($rows as $row) {
            fputcsv($fh, FormulaGuard::row($row));
        }
        rewind($fh);
        File::put($path, stream_get_contents($fh));
        fclose($fh);
    }

    /**
     * @return array{0: string, 1: string} [pvz_id, чистый адрес]
     */
    private function parsePvz(string $addressLine): array
    {
        if (preg_match('/^ПВЗ Яндекс Доставки \(№([^)]+)\):\s*(.*)$/s', $addressLine, $m) === 1) {
            return [$m[1], $m[2]];
        }

        return ['', $addressLine];
    }
}
