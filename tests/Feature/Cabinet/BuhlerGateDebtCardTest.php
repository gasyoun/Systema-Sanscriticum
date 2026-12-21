<?php

declare(strict_types=1);

namespace Tests\Feature\Cabinet;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Payment;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Checkout\BuhlerBlockClubGate;
use App\Services\DebtPaymentResolver;
use App\Services\StudentDebtsService;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * 17-12-2026: карточка долга Бюлера в кабинете. Блок 13+ без оплаченной
 * «Шикши»/«Ария» чекаут не продаёт (BuhlerBlockClubGate, #4832/#4834), но
 * кнопка оставалась — и «просто перезагружала» страницу: отказ уходил в
 * $errors, которые кабинет не рисует. Теперь кабинет объясняет причину на
 * месте, а ссылки в вариантах оплаты живы для напоминаний и бота поддержки.
 */
class BuhlerGateDebtCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'features.cabinet_hybrid' => true,
            'features.debt_pay_per_block' => true,
            'features.buhler_block_club_gate' => true,
            'membership.buhler_block_gate.min_block' => 13,
            'membership.buhler_block_gate.deadline' => '2026-12-19 23:59:59',
        ]);
    }

    /** Долг Бюлера: текущий блок — старший из $debtBlocks, всё до него оплачено. */
    private function buhlerDebt(User $user, array $debtBlocks = [13]): Course
    {
        $course = Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG,
            'is_active' => true,
            'title' => 'Грамматика по Бюлеру гр.27',
        ]);

        $last = max($debtBlocks);
        for ($n = 1; $n <= $last; $n++) {
            CourseBlock::factory()->for($course)->create(['number' => $n, 'is_current' => $n === $last]);
        }

        for ($n = 1; $n < min($debtBlocks); $n++) {
            Payment::create([
                'user_id' => $user->id, 'course_id' => $course->id,
                'amount' => 8000, 'tariff' => 'block_'.$n, 'status' => 'paid',
                'start_block' => $n, 'end_block' => $n, 'is_conditional' => false,
            ]);
        }

        foreach ($debtBlocks as $n) {
            $this->createBlockTariff($course, $n);
        }

        return $course;
    }

    private function blockTariff(Course $course, int $n): Tariff
    {
        return Tariff::where('course_id', $course->id)->where('block_number', $n)->firstOrFail();
    }

    private function createBlockTariff(Course $course, int $n): Tariff
    {
        return Tariff::create([
            'course_id' => $course->id, 'title' => 'Блок '.$n, 'type' => 'block',
            'block_number' => $n, 'price' => 8000, 'is_active' => true,
        ]);
    }

    private function optionsFor(User $user, Course $course): array
    {
        $debt = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertNotNull($debt, 'долг не собрался — фикстура сломалась');

        return app(DebtPaymentResolver::class)->optionsFor($debt, $user);
    }

    private function payPlan(User $user, string $when): void
    {
        $club = Course::factory()->create(['slug' => 'club']);
        $paidAt = Carbon::parse($when, 'Europe/Moscow');

        $payment = Payment::create([
            'user_id' => $user->id,
            'course_id' => $club->id,
            'amount' => 2000,
            'tariff' => 'membership_club_1m',
            'status' => 'paid',
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);

        ClubMembership::create([
            'user_id' => $user->id,
            'payment_id' => $payment->id,
            'tier_code' => MembershipTier::Club,
            'term_months' => 1,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'grace_until' => now()->addMonth()->addDays(3),
            'source' => ClubMembership::SOURCE_OFFER_PAYMENT,
        ]);
    }

    public function test_access_page_explains_the_gate_instead_of_a_dead_button(): void
    {
        $user = User::factory()->create();
        $course = $this->buhlerDebt($user);
        $tariff = $this->blockTariff($course, 13);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertSee('id="debt-course-'.$course->id.'"', false)
            // Цена на месте, но ссылки на чекаут нет.
            ->assertSee('Блок №13 — 8 000 ₽')
            ->assertDontSee('href="'.route('checkout.show', $tariff).'"', false)
            ->assertSee('data-testid="debt-club-gate"', false)
            ->assertSee('Сначала оплатите подписку «Шикша» или «Арий»')
            ->assertSee('Оформить подписку')
            ->assertSee('href="'.route('membership.landing').'"', false);
    }

    public function test_classic_dashboard_explains_the_gate_too(): void
    {
        config(['features.cabinet_hybrid' => false]);

        $user = User::factory()->create();
        $course = $this->buhlerDebt($user);

        // Карточка долга в «Мои долги»: та же приглушенная плашка и пояснение,
        // что и на hybrid-странице.
        $this->actingAs($user)->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('data-testid="debt-club-gate"', false)
            ->assertSee('Сначала оплатите подписку «Шикша» или «Арий»')
            ->assertSee('aria-disabled="true"', false);
    }

    public function test_home_card_leads_to_the_debt_card_not_to_the_refusal(): void
    {
        $user = User::factory()->create();
        $course = $this->buhlerDebt($user);
        $tariff = $this->blockTariff($course, 13);

        // Карточка «Нужно действие по оплате»: единственная кнопка была
        // закрыта гейтом — теперь ведёт туда, где объяснено, что делать.
        $this->actingAs($user)->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Как оплатить')
            ->assertSee('href="'.route('student.access').'#debt-course-'.$course->id.'"', false)
            ->assertDontSee('href="'.route('checkout.show', $tariff).'"', false);
    }

    public function test_resolver_keeps_the_link_and_reports_the_gate(): void
    {
        $user = User::factory()->create();
        $course = $this->buhlerDebt($user);
        $tariff = $this->blockTariff($course, 13);

        $opts = $this->optionsFor($user, $course);

        $this->assertSame('tariff', $opts['type']);
        // Ссылка остаётся: напоминания и бот поддержки шлют её студенту.
        $this->assertSame(route('checkout.show', $tariff), $opts['blocks'][0]['url']);
        $this->assertSame(
            [
                'message' => app(BuhlerBlockClubGate::class)->refusal($user, $tariff),
                'url' => route('membership.landing'),
                'blocks' => [13],
                'whole' => false,
            ],
            $opts['club_gate'],
        );
    }

    public function test_only_blocks_from_13_are_gated(): void
    {
        $user = User::factory()->create();
        $course = $this->buhlerDebt($user, debtBlocks: [12, 13]);
        $open = $this->blockTariff($course, 12);
        $gated = $this->blockTariff($course, 13);

        $opts = $this->optionsFor($user, $course);
        $this->assertSame([13], $opts['club_gate']['blocks']);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertSee('href="'.route('checkout.show', $open).'"', false)
            ->assertDontSee('href="'.route('checkout.show', $gated).'"', false);
    }

    public function test_whole_debt_payment_is_gated_in_both_bundle_flavours(): void
    {
        $user = User::factory()->create();
        $course = $this->buhlerDebt($user, debtBlocks: [12, 13]);

        // Фолбэк pay-bundle (POST): собирает цену из блоковых тарифов.
        $opts = $this->optionsFor($user, $course);
        $this->assertSame('POST', $opts['bundle']['method']);
        $this->assertTrue($opts['club_gate']['whole']);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertDontSee('action="'.route('student.debt.course.pay-bundle', $course).'"', false)
            ->assertDontSee('Оплатить все блоки');

        // Заведённый bundle-тариф (GET): гейт смотрит на конец диапазона.
        $bundle = Tariff::create([
            'course_id' => $course->id, 'title' => 'Блоки 12–13', 'type' => 'bundle',
            'start_block' => 12, 'end_block' => 13, 'price' => 16000, 'is_active' => true,
        ]);
        $opts = $this->optionsFor($user, $course);
        $this->assertSame('GET', $opts['bundle']['method']);
        $this->assertTrue($opts['club_gate']['whole']);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertDontSee('href="'.route('checkout.show', $bundle).'"', false);
    }

    public function test_full_course_tariff_is_gated_too(): void
    {
        $user = User::factory()->create();
        $course = Course::factory()->create(['slug' => BuhlerLessonPages::COURSE_SLUG]);
        for ($n = 1; $n <= 13; $n++) {
            CourseBlock::factory()->for($course)->create(['number' => $n]);
        }
        Tariff::create([
            'course_id' => $course->id, 'title' => 'Весь курс', 'type' => 'full',
            'price' => 104000, 'is_active' => true,
        ]);

        // Долг «весь курс» — как у классического должника без оплат.
        $opts = app(DebtPaymentResolver::class)->optionsFor((object) [
            'course_id' => $course->id,
            'debt_block_numbers' => range(1, 13),
            'has_arrangement' => false,
        ], $user);

        $this->assertNotNull($opts['full']);
        $this->assertSame(['blocks' => [], 'whole' => true], Arr::only($opts['club_gate'], ['blocks', 'whole']));
    }

    public function test_pay_bundle_fallback_refuses_before_a_payment(): void
    {
        $user = User::factory()->create();
        $course = $this->buhlerDebt($user, debtBlocks: [12, 13]);

        // Гейт стоял на GET-чекауте и payment.create, а этот POST шёл мимо.
        $this->actingAs($user)
            ->post(route('student.debt.course.pay-bundle', $course))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'Шикша'));

        $this->assertSame(0, Payment::where('user_id', $user->id)->where('status', 'pending')->count());
    }

    public function test_with_a_timely_paid_plan_the_button_is_back(): void
    {
        $user = User::factory()->create();
        $course = $this->buhlerDebt($user);
        $tariff = $this->blockTariff($course, 13);
        $this->payPlan($user, '2026-12-18 12:00:00');

        $this->assertNull($this->optionsFor($user, $course)['club_gate']);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertSee('href="'.route('checkout.show', $tariff).'"', false)
            ->assertDontSee('data-testid="debt-club-gate"', false);
    }

    public function test_flag_off_keeps_the_button_as_before(): void
    {
        config(['features.buhler_block_club_gate' => false]);

        $user = User::factory()->create();
        $course = $this->buhlerDebt($user);
        $tariff = $this->blockTariff($course, 13);

        $this->assertNull($this->optionsFor($user, $course)['club_gate']);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertSee('href="'.route('checkout.show', $tariff).'"', false)
            ->assertDontSee('data-testid="debt-club-gate"', false);
    }
}
