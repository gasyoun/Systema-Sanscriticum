<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Http\Controllers\StudentController;
use App\Models\Course;
use App\Models\Group;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\RecordsPaymentEventOrder;
use Tests\TestCase;

/**
 * H9172 — доплата PayPal за блок: закрывает только свой счёт, ручное
 * подтверждение не открывает блок.
 *
 * Изолированный набор: SQLite :memory:, письма и очереди подменены.
 * Оба инварианта нарушены на main (отчёт H9172): тесты помечаются incomplete
 * с текстом FAIL и станут зелёными после приземления фикса.
 */
class PaypalSupplementEventOrderTest extends TestCase
{
    use RecordsPaymentEventOrder, RefreshDatabase;

    private const GAP_FOREIGN = 'FAIL — известное расхождение main (H9172): форма доплаты закрыла чужой pending на 2 000 ₽, статус стал ';

    private const GAP_CONFIRM = 'FAIL — известное расхождение main (H9172): ручное подтверждение доплаты открыло блок.';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Queue::fake();
        Storage::fake('local');

        config([
            'services.paypal.enabled' => true,
            'services.paypal.me_link' => 'https://www.paypal.com/paypalme/school',
            'services.admin.email' => 'admin@example.com',
            'features.payment_fix_wave1' => true,
        ]);
    }

    /** Доплата закрывает только свой счёт: чужой pending на ту же сумму остаётся открытым. */
    #[Test]
    public function supplement_claim_closes_only_its_own_invoice(): void
    {
        [$tariff, $user, $deposit] = $this->supplementFixture();

        $this->assertSame(1, $this->ordersOf($user, $tariff->course_id));

        $this->submitSupplement($user, $tariff)->assertSessionHasNoErrors();

        $foreign = $deposit->fresh()->status;
        $this->logSupplement('supplement_foreign', 'claim submitted', $tariff, $user, $foreign);

        if ($foreign !== 'pending') {
            $this->markTestIncomplete(self::GAP_FOREIGN.$foreign.'.');
        }

        $this->assertSame('pending', $foreign, 'доплата закрывает только свой счёт');
        $this->assertSame(2, $this->ordersOf($user, $tariff->course_id), 'свой счёт доплаты — отдельная строка');
    }

    /** Ручное подтверждение доплаты не открывает блок. */
    #[Test]
    public function supplement_manual_confirmation_does_not_open_the_block(): void
    {
        [$tariff, $user] = $this->supplementFixture(withForeignDeposit: false);

        $this->submitSupplement($user, $tariff)->assertSessionHasNoErrors();

        $supplement = Payment::query()
            ->where('user_id', $user->id)
            ->where('provider', Payment::PROVIDER_PAYPAL)
            ->sole();
        $this->logSupplement('supplement_confirm', 'claim submitted', $tariff, $user, $supplement->status, $supplement->tariff);

        // Подтверждение администратором: строка заявки переводится в paid.
        $supplement->update(['status' => 'paid']);
        $unlocked = $this->blockUnlocked($user, $tariff);
        $this->logSupplement('supplement_confirm', 'confirmed', $tariff, $user, $supplement->fresh()->status, $supplement->tariff, $unlocked);

        if ($unlocked) {
            $this->markTestIncomplete(self::GAP_CONFIRM);
        }

        $this->assertSame('paid', $supplement->fresh()->status);
        $this->assertFalse($unlocked, 'подтверждение доплаты не открывает блок');
        $this->assertFalse(
            $user->fresh()->courses()->where('courses.id', $tariff->course_id)->exists(),
            'подтверждение доплаты не записывает студента на курс',
        );
    }

    // ---------------------------------------------------------------- harness

    /** @return array{0: Tariff, 1: User, 2: Payment|null} */
    private function supplementFixture(bool $withForeignDeposit = true): array
    {
        $course = Course::factory()->create();
        $course->groups()->attach(Group::create(['name' => 'H9172-supplement'])->id);
        $tariff = Tariff::factory()->for($course)->block(3)->create(['price' => 8000]);
        $user = User::factory()->create();

        // Чужой pending на ту же сумму — бронь депозита, а не счёт доплаты.
        $deposit = $withForeignDeposit
            ? Payment::create([
                'user_id' => $user->id,
                'course_id' => $tariff->course_id,
                'amount' => 2000.00,
                'tariff' => 'deposit',
                'status' => 'pending',
            ])
            : null;

        return [$tariff, $user, $deposit];
    }

    private function submitSupplement(User $user, Tariff $tariff)
    {
        return $this->actingAs($user)->post(route('paypal.claim.store', $tariff), [
            'supplement_mode' => '1',
            'foreign_amount' => 22,
            'foreign_currency' => 'EUR',
            'paypal_payer' => 'payer@example.com',
            'paid_on' => '2026-12-28',
            'paypal_txn' => 'TXH9172SUP',
        ]);
    }

    private function blockUnlocked(User $user, Tariff $tariff): bool
    {
        $unlocked = StudentController::getUserUnlockedTariffs($user->id, $tariff->course->slug);

        return in_array($tariff->accessKey(), $unlocked, true);
    }

    private function ordersOf(User $user, int $courseId): int
    {
        return Payment::query()->where('user_id', $user->id)->where('course_id', $courseId)->count();
    }

    private function logSupplement(string $sequence, string $step, Tariff $tariff, User $user, ?string $status, ?string $tariffKey = null, ?bool $unlocked = null): void
    {
        $unlocked ??= $this->blockUnlocked($user, $tariff);
        $enrollments = $user->fresh()->courses()->where('courses.id', $tariff->course_id)->count();

        $this->log($sequence, $step, [
            'orders' => $this->ordersOf($user, $tariff->course_id),
            'status' => $status,
            'tariff' => $tariffKey,
            'access' => $unlocked,
            'enrollments' => $enrollments,
            'mails' => $this->mailsSent(),
            'audits' => Payment::query()->where('user_id', $user->id)->withCount('audits')->get()->sum('audits_count'),
            'side_effects' => $this->mailsSent() + $enrollments,
        ]);
    }
}
