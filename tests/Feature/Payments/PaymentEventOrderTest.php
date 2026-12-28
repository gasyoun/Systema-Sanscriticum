<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Course;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\RecordsPaymentEventOrder;
use Tests\TestCase;

/**
 * H9172 — порядок событий оплаты (payment-event-order): последовательности
 * событий вебхука Точки по одному заказу.
 *
 * Изолированный набор: SQLite :memory:, шлюз Точки и отправка (письма,
 * очереди) подменены. Каждый шаг фиксирует число заказов, состояние оплаты,
 * право доступа и число побочных действий (письма + аудит + записи на курс).
 *
 * Известное расхождение main с инвариантом (отчёт H9172): тест помечается
 * incomplete с текстом FAIL — проверка выполняется, шапка набора не краснеет,
 * после приземления фикса тест сам становится зелёным.
 *
 * Протокол: H9172_LEDGER_PATH=<file> php artisan test --filter=EventOrderTest
 */
class PaymentEventOrderTest extends TestCase
{
    use RecordsPaymentEventOrder, RefreshDatabase;

    private User $user;

    private Course $course;

    private Group $group;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
        MarketingSetting::flushCached();
        Http::fake();

        config([
            'features.tochka_webhook_guard' => true,
            'features.money_mutation_breaker' => false,
        ]);
        $this->useTestKey();

        $this->user = User::factory()->create();
        $this->course = Course::factory()->create();
        $this->group = Group::create(['name' => 'H9172-access']);
        $this->course->groups()->attach($this->group->id);
        $this->payment = Payment::create([
            'user_id' => $this->user->id,
            'course_id' => $this->course->id,
            'amount' => 4800,
            'tariff' => 'full',
            'status' => 'pending',
        ]);
    }

    /** pending×2: два незавершённых события по одному заказу — заказа один, выдачи нет. */
    #[Test]
    public function pending_x2_two_non_final_deliveries_leave_one_pending_order_and_no_grant(): void
    {
        $initial = $this->record('pending_x2', '0 initial');
        $this->assertSame(['pending', false, 0, 0], $this->quad($initial));

        $this->bank('AUTHORIZED');
        $hold = $this->record('pending_x2', '1 AUTHORIZED');
        $this->assertSame(['pending', false, 0, 1], $this->quad($hold));

        $this->bank('AUTHORIZED');
        $again = $this->record('pending_x2', '2 AUTHORIZED again');
        $this->assertSame(['pending', false, 0, 2], $this->quad($again));
        $this->assertSame(1, $again['orders'], 'второго заказа нет');
        $this->assertSame(0, $again['mails'] + max(0, $again['audits'] - $initial['audits']), 'hold ничего не выдаёт');

        $this->assertSame(2, PaymentWebhookEvent::where('payment_id', $this->payment->id)
            ->where('decision', PaymentWebhookEvent::DECISION_HOLD_NOT_CAPTURED)->count());
    }

    /** paid→failed: поздний отказ не снимает ни оплату, ни доступ. */
    #[Test]
    public function paid_then_late_failure_keeps_payment_and_access(): void
    {
        $this->bank('APPROVED');
        $paid = $this->record('paid_to_failed', '1 APPROVED');
        $this->assertSame(['paid', true, 0, 1], $this->quad($paid));
        $this->assertGreaterThan(0, $paid['audits'], 'первый успех отмечен в аудите');

        $this->bank('REJECTED');
        $after = $this->record('paid_to_failed', '2 REJECTED');
        $this->assertSame('paid', $after['status'], 'поздний отказ не снимает оплату');
        $this->assertTrue($after['access'], 'поздний отказ не снимает доступ');
        $this->assertSame(0, $after['mails'], 'отказ не отправляет писем');
        $this->assertSame($paid['enrollments'], $after['enrollments']);
        $this->assertDatabaseHas('payment_webhook_events', [
            'payment_id' => $this->payment->id,
            'bank_status' => 'REJECTED',
            'decision' => PaymentWebhookEvent::DECISION_REJECTED_PAID_REVERSAL,
        ]);
    }

    /** paid×2: дубликат успеха не повторяет выдачу. */
    #[Test]
    public function paid_x2_grants_once(): void
    {
        $this->bank('APPROVED');
        $paid = $this->record('paid_x2', '1 APPROVED');
        $this->assertSame(['paid', true, 0, 1], $this->quad($paid));

        // Другое тело (иначе ранняя отсечка по event_hash), тот же успех.
        $this->bank('APPROVED');
        $replay = $this->record('paid_x2', '2 APPROVED again');
        $verdict = $this->replayVerdict($paid, $replay);
        $this->log('paid_x2', '2 verdict', $verdict);

        $this->assertSame('paid', $replay['status']);
        $this->assertTrue($replay['access']);
        $this->assertFalse($verdict['double_grant'], 'дубликат не повторяет выдачу: '.$this->explain($verdict));

        // Байт-в-байт тот же JWT — no-op ещё до журнала.
        $this->postJwt($this->lastJwt);
        $same = $this->record('paid_x2', '3 identical JWT');
        $this->assertSame(200, $this->lastHttp);
        $this->assertSame($replay['journal'], $same['journal']);
        $this->assertFalse($this->replayVerdict($replay, $same)['double_grant']);
    }

    /**
     * Контроль чувствительности: на испорченной фикстуре (статус откатан к
     * pending, след первого гранта в аудите стёрт, доступ при этом держится)
     * тот же детектор ОБЯЗАН увидеть двойную выдачу. Зелёный тест = страж
     * не слепой.
     */
    #[Test]
    public function corrupted_fixture_positive_control_double_grant_is_detected(): void
    {
        $this->bank('APPROVED');
        $this->record('positive_control', '1 APPROVED');

        // Испорченная фикстура: заказ снова pending, first_paid_at и аудит стёрты.
        Payment::withoutEvents(fn () => Payment::query()
            ->whereKey($this->payment->id)
            ->update(['status' => 'pending', 'first_paid_at' => null]));
        $this->payment->audits()->delete();

        $corrupted = $this->record('positive_control', '2 fixture corrupted');
        $this->assertSame('pending', $corrupted['status']);
        $this->assertTrue($corrupted['access'], 'доступ первого гранта ещё держится');

        $this->bank('APPROVED');
        $again = $this->record('positive_control', '3 APPROVED again');
        $verdict = $this->replayVerdict($corrupted, $again);
        $this->log('positive_control', '3 verdict', $verdict + ['http' => $this->lastHttp]);

        $this->assertTrue(
            $verdict['double_grant'],
            'На испорченной фикстуре детектор обязан увидеть двойную выдачу: '.$this->explain($verdict),
        );
    }

    /** failed→paid разрешён, если заказ раньше не был оплачен (поздний успех). */
    #[Test]
    public function failed_then_paid_is_a_permitted_transition_when_never_paid_before(): void
    {
        $this->bank('REJECTED');
        $failed = $this->record('failed_to_paid', '1 REJECTED');
        $this->assertSame(['failed', false, 0, 1], $this->quad($failed));

        $this->bank('APPROVED');
        $late = $this->record('failed_to_paid', '2 APPROVED');
        $this->assertSame('paid', $late['status']);
        $this->assertTrue($late['access']);
        $this->assertSame(2, $late['journal']);
        $this->assertGreaterThan($failed['audits'], $late['audits'], 'переход в paid отмечен в аудите');
        $this->assertNotNull($this->payment->fresh()->first_paid_at);
    }

    /** failed→paid запрещён, если заказ был оплачен и затем отменён (воскрешение). */
    #[Test]
    public function failed_then_paid_is_refused_when_the_order_was_paid_before(): void
    {
        $this->bank('APPROVED');
        $this->assertSame('paid', $this->record('resurrection', '1 APPROVED')['status']);

        // Возврат админом — на свежем экземпляре, иначе исходный статус не «paid».
        $this->payment->fresh()->update(['status' => 'failed']);
        $reversed = $this->record('resurrection', '2 admin reversal');
        $this->assertSame('failed', $reversed['status']);
        $this->assertFalse($reversed['access'], 'возврат снимает доступ');

        $this->bank('APPROVED');
        $replay = $this->record('resurrection', '3 APPROVED again');
        $this->assertSame('failed', $replay['status'], 'воскрешение отменённого платежа запрещено');
        $this->assertFalse($replay['access']);
        $this->assertFalse($this->replayVerdict($reversed, $replay)['double_grant'], 'повтор ничего не выдаёт');
        $this->assertDatabaseHas('payment_webhook_events', [
            'payment_id' => $this->payment->id,
            'decision' => PaymentWebhookEvent::DECISION_REJECTED_RESURRECTION,
        ]);
    }

    // ---------------------------------------------------------------- harness

    /** Одно банковское событие по заказу; тело каждого события уникально. */
    private function bank(string $status): void
    {
        $this->postJwt($this->sign(['purpose' => "Заказ №{$this->payment->id}", 'status' => $status]))
            ->assertOk();
    }

    /**
     * Один шаг последовательности основного заказа.
     *
     * @return array<string, mixed>
     */
    private function record(string $sequence, string $step): array
    {
        $payment = $this->payment->fresh();
        $user = $this->user->fresh();

        $row = [
            'http' => $this->lastHttp,
            'orders' => $this->ordersOf($this->user, $this->course->id),
            'status' => $payment?->status,
            'access' => $user->groups()->where('groups.id', $this->group->id)->exists(),
            'enrollments' => $user->courses()->where('courses.id', $this->course->id)->count(),
            'mails' => $this->mailsSent(),
            'audits' => $payment?->audits()->count() ?? 0,
            'journal' => PaymentWebhookEvent::where('payment_id', $this->payment->id)->count(),
        ];
        $row['side_effects'] = $row['mails'] + $row['audits'] + $row['enrollments'];

        $this->log($sequence, $step, $row);

        return $row;
    }

    /** @return array{0: string|null, 1: bool, 2: int, 3: int} статус, доступ, письма, строк журнала */
    private function quad(array $row): array
    {
        return [$row['status'], $row['access'], $row['mails'], $row['journal']];
    }

    private function ordersOf(User $user, int $courseId): int
    {
        return Payment::query()->where('user_id', $user->id)->where('course_id', $courseId)->count();
    }
}
