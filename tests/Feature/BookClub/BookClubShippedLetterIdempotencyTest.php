<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use App\Mail\BookClubOrderShippedMail;
use App\Models\BookClubOrder;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;
use LogicException;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;
use Throwable;

/**
 * H9149 — аудит идемпотентности «Книжного клуба», контур уведомления: письмо
 * покупателю из updated-хука заказа (BookClubOrder → BookClubOrderShippedMail).
 * Контур заказа — BookClubIdempotencyAuditTest, отправление Яндекс Доставки —
 * BookClubShipmentGatewayContractTest.
 *
 * Изоляция: тестовая SQLite, SMTP подменён transport-ом, который складывает
 * письма в память и не ходит в сеть; очередь sync, как в phpunit.xml.
 *
 * Разделение результатов (verifier H9149): всё ниже — МОДЕЛЬ на тестовой БД.
 * Натурных измерений на боевой очереди не проводилось.
 *
 * Тесты с префиксом `test_gap_` — характеризация известных пробелов: зелёные,
 * пока пробел на месте, и краснеют, когда его закроют. Реестр —
 * docs/BOOK_CLUB_SHIPMENT.md, раздел «Идемпотентность».
 */
class BookClubShippedLetterIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    /** Счётчик писем, дошедших до transport-а: sent + optional after-send hook. */
    private object $postman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->postman = new class
        {
            /** @var list<SentMessage> */
            public array $sent = [];

            /** @var null|callable(): void */
            public $afterSend = null;
        };

        // Подменённый клиент отправки: in-memory transport вместо SMTP.
        app('mail.manager')->extend('h9149-audit', fn (array $config) => new class($this->postman) extends AbstractTransport
        {
            public function __construct(private readonly object $postman)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $this->postman->sent[] = $message;

                if ($this->postman->afterSend !== null) {
                    ($this->postman->afterSend)();
                }
            }

            public function __toString(): string
            {
                return 'h9149-audit';
            }
        });

        config([
            'mail.default' => 'h9149-audit',
            'mail.mailers.h9149-audit' => ['transport' => 'h9149-audit'],
        ]);
    }

    public function test_letter_repeat_shipped_save_sends_the_letter_once(): void
    {
        $order = $this->paidOrder();

        $order->update(['status' => BookClubOrder::STATUS_SHIPPED, 'tracking_number' => 'RU-000000001']);

        $this->assertCount(1, $this->postman->sent);
        $shippedAt = $order->refresh()->shipped_at->toDateTimeString();

        // Повтор того же сохранения (другой обработчик: тот же статус, поправленный
        // трек) и холостой повтор.
        $order->update(['status' => BookClubOrder::STATUS_SHIPPED, 'tracking_number' => 'RU-000000002']);
        $order->update(['status' => BookClubOrder::STATUS_SHIPPED]);

        $this->assertCount(1, $this->postman->sent);
        $this->assertSame($shippedAt, $order->refresh()->shipped_at->toDateTimeString());
    }

    public function test_gap_letter_crash_between_the_status_write_and_the_queue_write_is_not_recovered_by_a_repeat(): void
    {
        Queue::extend('h9149-crash-before-enqueue', fn () => new class implements ConnectorInterface
        {
            public function connect(array $config)
            {
                return new class extends SyncQueue
                {
                    public function push($job, $data = '', $queue = null)
                    {
                        throw new RuntimeException('crash: status written, letter not yet queued');
                    }
                };
            }
        });
        config(['queue.connections.h9149-crash-before-enqueue' => ['driver' => 'h9149-crash-before-enqueue']]);

        $order = $this->paidOrder();
        config(['queue.default' => 'h9149-crash-before-enqueue']);

        try {
            $crash = $this->captureThrown(RuntimeException::class, fn () => $order->update([
                'status' => BookClubOrder::STATUS_SHIPPED,
                'tracking_number' => 'RU-000000001',
            ]));
        } finally {
            config(['queue.default' => 'sync']);
        }

        $this->assertSame('crash: status written, letter not yet queued', $crash->getMessage());

        // Статус записан (автокоммит), письма нет.
        $this->assertSame(BookClubOrder::STATUS_SHIPPED, $order->refresh()->status);
        $this->assertNotNull($order->shipped_at);
        $this->assertCount(0, $this->postman->sent);

        // Повтор тем же обработчиком: wasChanged('status') уже false — письма по-прежнему нет.
        $order->update(['status' => BookClubOrder::STATUS_SHIPPED, 'tracking_number' => 'RU-000000002']);

        // GAP H9149-G3: письмо об отправке потеряно безвозвратно для повтора.
        $this->assertCount(0, $this->postman->sent);
    }

    public function test_gap_letter_timeout_with_unknown_outcome_leaves_a_single_attempt_and_nothing_to_reconcile_from(): void
    {
        // SMTP принял тело письма, соединение оборвалось до ответа — исход неизвестен.
        $this->postman->afterSend = fn () => throw new TransportException(
            'timeout: no reply after the message body was accepted',
        );

        $order = $this->paidOrder();

        $this->captureThrown(TransportException::class, fn () => $order->update([
            'status' => BookClubOrder::STATUS_SHIPPED,
            'tracking_number' => 'RU-000000001',
        ]));

        $this->assertCount(1, $this->postman->sent);
        $this->assertSame(BookClubOrder::STATUS_SHIPPED, $order->refresh()->status);

        $order->update(['status' => BookClubOrder::STATUS_SHIPPED, 'tracking_number' => 'RU-000000002']);

        // Дубля нет, но и сверки нет: повторы не шлют, а была ли доставка — из заказа не видно.
        $this->assertCount(1, $this->postman->sent);

        // GAP H9149-G4: у заказа нет следа попытки отправки письма (нет outbox/метки).
        $markers = collect((new BookClubOrder)->getFillable())
            ->filter(fn (string $column) => preg_match('/(^|_)(mail|notif|outbox)(_|$)|sent_at/', $column) === 1);

        $this->assertCount(0, $markers);
    }

    public function test_gap_letter_queue_redelivery_sends_the_letter_again(): void
    {
        $order = $this->paidOrder();

        $order->update(['status' => BookClubOrder::STATUS_SHIPPED, 'tracking_number' => 'RU-000000001']);

        $this->assertCount(1, $this->postman->sent);

        // Модель повтора job-а воркером (worker умер после send, job вернулся в очередь).
        // Адрес берём там же, где его берёт хук заказа, — сам mailable адреса не несёт.
        $letter = new BookClubOrderShippedMail($order);
        $letter->to($order->user->email);

        app(Dispatcher::class)->dispatchSync(new SendQueuedMailable($letter));

        // GAP H9149-G4: job не идемпотентен и не уникален — покупатель получает второе письмо.
        $this->assertCount(2, $this->postman->sent);
    }

    private function paidOrder(): BookClubOrder
    {
        $user = User::factory()->create(['email' => 'reader@example.test']);

        // Платёж — без событий модели: нас интересует письмо заказа, а не хуки Payment.
        $payment = Payment::withoutEvents(fn () => Payment::create([
            'user_id' => $user->id,
            'course_id' => null,
            'amount' => 300,
            'tariff' => 'book_club_delivery',
            'status' => 'paid',
        ]));

        return BookClubOrder::create([
            'payment_id' => $payment->id,
            'user_id' => $user->id,
            'status' => BookClubOrder::STATUS_PAID,
            'mode' => BookClubOrder::MODE_DELIVERY_ONLY,
            'planeta_email' => 'backer@example.test',
            'planeta_order_number' => '20241121-4433387',
            'recipient_name' => 'Иванов Иван Иванович',
            'country_code' => 'RU',
            'city' => 'Москва',
            'postal_code' => '119019',
            'address_line' => 'ПВЗ Яндекс Доставки (№123): Арбат, д. 1',
            'amount' => 300,
            'delivery_amount' => 300,
        ]);
    }

    private function captureThrown(string $class, callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $e) {
            $this->assertInstanceOf($class, $e, 'Поймано '.get_class($e).': '.$e->getMessage());

            return $e;
        }

        $this->fail("Ожидалось исключение {$class}, но действие прошло без ошибки.");

        throw new LogicException('unreachable');
    }
}
