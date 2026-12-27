<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use App\Models\Book;
use App\Models\BookClubOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\TestCase;
use Throwable;

/**
 * H9149 — создание отправления Яндекс Доставки. API-адаптера в репозитории
 * НЕТ: PR #4881 дал только CSV-мост оператору (`book-club:export-shipment`),
 * ключа `services.yandex_delivery` в config тоже нет (GAP H9149-G1).
 *
 *  - `test_bridge_*` исполняются сейчас и закрепляют то, что мост уже даёт
 *    будущему адаптеру: стабильный уникальный ключ отправки `BC-<заказ>-<посылка>`
 *    и нейтральность повтора (статусы не меняются, писем нет);
 *  - `test_contract_*` — предрегистрированный контракт адаптера. До появления
 *    класса `App\Services\BookClub\YandexDeliveryGateway` они skipped с меткой
 *    GAP H9149-G1 и включаются сами.
 *
 * Изоляция: тестовая SQLite, сеть заменена Http::fake, писем нет. Поведение
 * боевого API Яндекс Доставки по дублям ключа здесь НЕ измерялось.
 */
class BookClubShipmentGatewayContractTest extends TestCase
{
    use RefreshDatabase;

    /** Предмет контракта — класс ещё не существует (GAP H9149-G1). */
    private const GATEWAY = 'App\\Services\\BookClub\\YandexDeliveryGateway';

    /** createShipment(string $idempotencyKey, array $parcel): string — id отправления. */
    private const CONTRACT_CREATE = 'createShipment';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
    }

    // ------------------------------------------------------------------
    // CSV-мост — что уже есть и на что опереться адаптеру
    // ------------------------------------------------------------------

    public function test_bridge_key_is_stable_and_unique_across_repeats(): void
    {
        $book = Book::query()->where('slug', 'shkolnye-lekcii')->firstOrFail();
        $purchase = $this->order([
            'book_id' => $book->id,
            'mode' => BookClubOrder::MODE_PURCHASE,
            'books_count' => 3,
            'address_line' => 'ПВЗ Яндекс Доставки (№77): Арбат, д. 2',
        ]);
        $deliveryOnly = $this->order(['planeta_order_number' => '20241121-0000002']);

        $first = $this->export();
        $second = $this->export();

        $this->assertFileExists($first.'/yandex-ru.csv');
        $this->assertFileEquals($first.'/yandex-ru.csv', $second.'/yandex-ru.csv');

        $keys = $this->column($first.'/yandex-ru.csv', 'order_id');

        // 3 книги = 2 посылки; delivery_only = 1 посылка. Ключ повторяется байт-в-байт.
        $this->assertSame(
            ['BC-'.$purchase->id.'-1', 'BC-'.$purchase->id.'-2', 'BC-'.$deliveryOnly->id.'-1'],
            $keys,
        );
        $this->assertCount(count($keys), array_unique($keys), 'ключ отправки уникален внутри выгрузки');
    }

    public function test_bridge_repeat_leaves_orders_and_letters_untouched(): void
    {
        $this->order();
        $this->order(['planeta_order_number' => '20241121-0000002']);

        $this->export();
        $this->export();

        $this->assertSame(2, BookClubOrder::query()->where('status', BookClubOrder::STATUS_PAID)->count());
        $this->assertSame(0, BookClubOrder::query()->whereNotNull('shipped_at')->count());
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    // ------------------------------------------------------------------
    // Контракт адаптера — GAP H9149-G1, включается с появлением класса
    // ------------------------------------------------------------------

    public function test_contract_repeat_and_a_second_handler_get_one_shipment_id_without_a_second_create(): void
    {
        $gateway = $this->gateway();
        $carrier = $this->carrier();

        $ids = [
            $gateway->{self::CONTRACT_CREATE}('BC-1-1', $this->parcel()),
            $gateway->{self::CONTRACT_CREATE}('BC-1-1', $this->parcel()),
        ];

        $this->assertSame(['YD-000000001', 'YD-000000001'], $ids);
        $this->assertSame(1, $carrier->creates, 'повтор сверяется, а не создаёт второе отправление');
        $this->assertSame(['BC-1-1' => 'YD-000000001'], $carrier->registered);
    }

    public function test_contract_crash_after_the_carrier_reply_before_the_local_record_is_reconciled_by_the_retry(): void
    {
        $gateway = $this->gateway();
        $carrier = $this->carrier();

        // Перевозчик уже создал отправление; процесс умер до локальной записи.
        $carrier->registered = ['BC-1-1' => 'YD-000000001'];

        $retry = $gateway->{self::CONTRACT_CREATE}('BC-1-1', $this->parcel());

        $this->assertSame('YD-000000001', $retry);
        $this->assertSame(0, $carrier->creates, 'повтор не должен доходить до create у перевозчика');
    }

    public function test_contract_timeout_with_unknown_outcome_never_makes_a_second_shipment(): void
    {
        $gateway = $this->gateway();
        $carrier = $this->carrier();

        // A: запрос дошёл до перевозчика, ответ потерян — повтор подхватывает тот же id.
        $carrier->failure = 'reply-lost';
        $this->captureThrown(Throwable::class, fn () => $gateway->{self::CONTRACT_CREATE}('BC-1-1', $this->parcel()));

        $carrier->failure = '';

        $this->assertSame('YD-000000001', $gateway->{self::CONTRACT_CREATE}('BC-1-1', $this->parcel()));
        $this->assertSame(1, $carrier->creates, 'перевозчика просили создать только один раз');

        // B: запрос не дошёл — повтор создаёт ровно одно отправление.
        $carrier->failure = 'request-lost';
        $this->captureThrown(Throwable::class, fn () => $gateway->{self::CONTRACT_CREATE}('BC-2-1', $this->parcel()));

        $carrier->failure = '';

        $this->assertSame('YD-000000002', $gateway->{self::CONTRACT_CREATE}('BC-2-1', $this->parcel()));
        $this->assertCount(2, $carrier->registered, 'по одному отправлению на ключ');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** До появления класса — skipped с меткой пробела, не зелёная пустышка. */
    private function gateway(): object
    {
        if (! class_exists(self::GATEWAY)) {
            $this->markTestSkipped(
                'GAP H9149-G1: API-адаптера Яндекс Доставки нет (только CSV-мост, PR #4881). '
                .'Контракт предрегистрирован — тест включится с появлением '.self::GATEWAY,
            );
        }

        return app(self::GATEWAY);
    }

    /**
     * Подменённый перевозчик: Http::fake, счётчики вызовов, сеть не трогается.
     *
     * Допущения контракта о проводе (менять только здесь):
     *  - шлюз ходит через Laravel HTTP-клиент, поэтому Http::fake его подменяет;
     *  - запрос сверки — path …/find, запрос создания — path …/create;
     *  - ключ идемпотентности уходит в теле полем `idempotency_key`;
     *  - ответ 200 {shipment_id: string|null}.
     *
     * @return object{registered: array<string, string>, creates: int, failure: string}
     */
    private function carrier(): object
    {
        $state = new class
        {
            /** @var array<string, string> */
            public array $registered = [];

            public int $creates = 0;

            /** reply-lost — запрос дошёл, ответ потерян; request-lost — запрос не дошёл. */
            public string $failure = '';
        };

        Http::fake(function (Request $request) use ($state) {
            $key = (string) ($request->data()['idempotency_key'] ?? '');
            $path = $request->getUri()->getPath();

            if (str_ends_with($path, '/find')) {
                return Http::response(['shipment_id' => $state->registered[$key] ?? null]);
            }

            if ($state->failure === 'request-lost') {
                throw new ConnectionException($state->failure);
            }

            $state->creates++;
            $state->registered[$key] ??= 'YD-'.sprintf('%09d', count($state->registered) + 1);

            if ($state->failure === 'reply-lost') {
                throw new ConnectionException($state->failure);
            }

            return Http::response(['shipment_id' => $state->registered[$key]]);
        });

        return $state;
    }

    /** @return array<string, mixed> */
    private function parcel(): array
    {
        return ['order_id' => 'BC-1-1', 'parcel_index' => 1, 'parcels_total' => 1];
    }

    /** @param  array<string, mixed>  $overrides */
    private function order(array $overrides = []): BookClubOrder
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
            'address_line' => 'ПВЗ Яндекс Доставки (№1): Арбат, д. 1',
            'phone' => '+79001234567',
            'amount' => 300,
            'delivery_amount' => 300,
        ], $overrides));
    }

    private function export(): string
    {
        $out = storage_path('app/testing-h9149-'.bin2hex(random_bytes(4)));

        Artisan::call('book-club:export-shipment', ['--country' => 'RU', '--out' => $out]);
        register_shutdown_function(fn () => File::deleteDirectory($out));

        return $out;
    }

    /** @return list<string> */
    private function column(string $path, string $header): array
    {
        $rows = array_map(
            fn (string $line) => str_getcsv($line),
            array_values(array_filter(explode("\n", trim(File::get($path))))),
        );
        $at = array_search($header, $rows[0], true);

        return array_map(fn (array $row) => $row[$at], array_slice($rows, 1));
    }

    private function captureThrown(string $class, callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $e) {
            $this->assertInstanceOf($class, $e);

            return $e;
        }

        $this->fail("Ожидалось исключение {$class}, но действие прошло без ошибки.");

        throw new LogicException('unreachable');
    }
}
