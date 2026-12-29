<?php

declare(strict_types=1);

namespace Tests\Feature\BookClub;

use App\Models\BookClubOrder;
use App\Models\Payment;
use App\Models\User;
use App\Services\BookClub\BookClubCheckout;
use Fiber;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * H9149 — аудит идемпотентности «Книжного клуба», контур заказа книги:
 * Payment + BookClubOrder в одной транзакции (`BookClubCheckout::createOrder`).
 * Письмо об отправке — BookClubShippedLetterIdempotencyTest, отправление
 * Яндекс Доставки — BookClubShipmentGatewayContractTest.
 *
 * Изоляция: тестовая SQLite, реальных платежей и отправок нет.
 *
 * Разделение результатов (verifier H9149): всё ниже — МОДЕЛЬ на тестовой БД.
 * Натурных измерений на боевой MySQL не проводилось; `lockForUpdate` на
 * SQLite — no-op, гонку сериализует сам движок (single writer).
 *
 * Тест с префиксом `test_gap_` — характеризация известного пробела: он зелёный,
 * пока пробел на месте, и краснеет, когда его закроют. Реестр пробелов —
 * docs/BOOK_CLUB_SHIPMENT.md, раздел «Идемпотентность».
 */
class BookClubIdempotencyAuditTest extends TestCase
{
    use RefreshDatabase;

    private const CRASH_MESSAGE = 'crash: payment row written, order row not yet';

    /** Одноразовое «падение» в creating-хуке заказа. */
    private bool $crashOnOrderCreating = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Слушатель живёт до конца процесса, но стреляет только пока поднят флаг.
        BookClubOrder::creating(function (): void {
            if ($this->crashOnOrderCreating) {
                throw new RuntimeException(self::CRASH_MESSAGE);
            }
        });
    }

    public function test_order_repeat_handler_is_refused_and_the_charge_is_not_repeated(): void
    {
        $user = User::factory()->create();

        $first = $this->createOrder($user, $this->criteria());

        $refusal = $this->captureThrown(ValidationException::class, fn () => $this->createOrder($user, $this->criteria()));

        $this->assertArrayHasKey('planeta_order_number', $refusal->errors());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, BookClubOrder::query()->count());
        $this->assertSame($first->payment_id, Payment::query()->sole()->id);
        $this->assertSame($first->id, BookClubOrder::query()->sole()->id);
    }

    public function test_order_crash_between_the_payment_row_and_the_order_row_leaves_nothing_and_the_retry_creates_one(): void
    {
        $user = User::factory()->create();

        // Падение ПОСЛЕ записи платежа, ДО записи заказа — внутри транзакции.
        $this->crashOnOrderCreating = true;

        $crash = $this->captureThrown(RuntimeException::class, fn () => $this->createOrder($user, $this->criteria()));

        $this->crashOnOrderCreating = false;
        $this->assertSame(self::CRASH_MESSAGE, $crash->getMessage());

        // Ни одного orphan-платежа: транзакция откатилась целиком.
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, BookClubOrder::query()->count());

        $order = $this->createOrder($user, $this->criteria());

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, BookClubOrder::query()->count());
        $this->assertSame($order->payment_id, Payment::query()->sole()->id);
    }

    public function test_order_two_concurrent_handlers_commit_exactly_one_charge(): void
    {
        // Файловая копия схемы: in-memory SQLite видна только своему соединению,
        // а гонке нужны два соединения к одной БД.
        $file = tempnam(sys_get_temp_dir(), 'h9149-race-');
        $default = DB::getDefaultConnection();
        $gate = new class
        {
            public bool $aWritten = false;
        };
        $outcome = new class
        {
            public Throwable|string|null $a = null;

            public Throwable|string|null $b = null;
        };
        $user = User::factory()->create();

        try {
            $schema = DB::select(
                "select sql from sqlite_master where sql is not null and name not like 'sqlite_%' "
                .'order by case type when \'table\' then 0 else 1 end, rowid',
            );

            foreach (['race_a', 'race_b'] as $name) {
                config([
                    "database.connections.{$name}" => [
                        'driver' => 'sqlite',
                        'database' => $file,
                        'prefix' => '',
                        'foreign_key_constraints' => false,
                    ],
                ]);
            }

            $builder = DB::connection('race_a')->getPdo();

            foreach ($schema as $row) {
                $builder->exec($row->sql);
            }

            // Обработчик A останавливается ровно после записи платежа:
            // транзакция открыта и не закоммичена.
            DB::connection('race_a')->listen(function (QueryExecuted $event) use ($gate): void {
                if (! $gate->aWritten && str_starts_with($event->sql, 'insert into "payments"')) {
                    $gate->aWritten = true;
                    Fiber::suspend();
                }
            });

            $run = function (string $slot) use ($outcome, $user): void {
                try {
                    $this->createOrder($user, $this->criteria());
                    $outcome->{$slot} = 'committed';
                } catch (Throwable $e) {
                    $outcome->{$slot} = $e;
                }
            };

            DB::setDefaultConnection('race_a');
            $handlerA = new Fiber(fn () => $run('a'));
            $handlerA->start();

            $this->assertTrue(
                $handlerA->isSuspended(),
                'Обработчик A должен стоять внутри открытой транзакции после записи платежа.',
            );

            // Обработчик B стартует, пока транзакция A не закоммичена:
            // его проверка дубля ещё ничего не видит.
            DB::setDefaultConnection('race_b');
            $handlerB = new Fiber(fn () => $run('b'));
            $handlerB->start();

            DB::setDefaultConnection('race_a');
            $handlerA->resume();

            $this->assertSame('committed', $outcome->a);
            $this->assertInstanceOf(QueryException::class, $outcome->b);
            $this->assertStringContainsString('locked', $outcome->b->getMessage());

            // Оба соединения читают один файл: после коммита A виден отовсюду, дубля нет.
            $this->assertSame(1, DB::connection('race_a')->table('payments')->count());
            $this->assertSame(1, DB::connection('race_a')->table('book_club_orders')->count());

            // Повтор проигравшего уже ПОСЛЕ коммита победителя — отказ, а не второй платёж.
            $run('b');

            $this->assertInstanceOf(ValidationException::class, $outcome->b);
            $this->assertSame(1, DB::connection('race_a')->table('payments')->count());
            $this->assertSame(1, DB::connection('race_a')->table('book_club_orders')->count());
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('race_a');
            DB::purge('race_b');
            @unlink($file);
        }
    }

    public function test_gap_order_schema_does_not_stop_a_second_charge_when_both_handlers_pass_the_check_together(): void
    {
        // Модель сорвавшейся гонки: проверку дубля прошли оба (критерии пустые),
        // до INSERT дошли оба. Останавливает ли их БД?
        $user = User::factory()->create();

        $this->createOrder($user, []);
        $this->createOrder($user, []);

        // GAP H9149-G2: уникального индекса на (planeta_email, planeta_order_number)
        // нет — второй платёж проходит. Единственная защита — прикладная проверка.
        $this->assertSame(2, Payment::query()->count());
        $this->assertSame(2, BookClubOrder::query()->count());
    }

    private function createOrder(User $user, array $criteria): BookClubOrder
    {
        return $this->checkout()->createOrder(
            $this->paymentAttributes($user),
            ['user_id' => $user->id] + $this->orderAttributes(),
            duplicateCriteria: $criteria,
            duplicateField: 'planeta_order_number',
            duplicateMessage: 'Доставка для этого заказа planeta уже оформлена.',
        );
    }

    private function checkout(): BookClubCheckout
    {
        return app(BookClubCheckout::class);
    }

    /** @return array<string, mixed> */
    private function paymentAttributes(User $user): array
    {
        return [
            'user_id' => $user->id,
            'course_id' => null,
            'amount' => 300,
            'tariff' => 'book_club_delivery',
            'status' => 'pending',
        ];
    }

    /** @return array<string, mixed> */
    private function orderAttributes(): array
    {
        return [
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
            'status' => BookClubOrder::STATUS_PENDING,
        ];
    }

    /** @return array<string, mixed> */
    private function criteria(): array
    {
        return ['planeta_email' => 'backer@example.test', 'planeta_order_number' => '20241121-4433387'];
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
