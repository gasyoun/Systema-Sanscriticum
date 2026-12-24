<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseBlock;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\StudentDiscount;
use App\Models\Tariff;
use App\Models\User;
use App\Services\DebtPaymentResolver;
use App\Services\StudentDebtsService;
use App\Support\BuhlerLessonPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Самостоятельная отсрочка плоского долга «не продлил» (без обещания).
 *
 * features.student_self_deferral: в карточке долга появляется «Отсрочить
 * платёж»; студент выбирает дату в пределах 14 дней, контроллер создаёт
 * одиночное активное PaymentPromise на сумму долга. Доступ не открывается.
 * После создания «Перенести дату» уже не показывается: один бесплатный
 * перенос на долг.
 */
class StudentSelfDeferralTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Детерминируем «сегодня» для границ окна: 23.12.2026, Москва.
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 12, 0, 0, config('app.timezone')));
        config(['features.cabinet_hybrid' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Курс с блоками №1 (оплачен) и №2 (текущий, долг 4 800 ₽). При
     * $withFulfilledHistory — два старых выполненных одиночных обещания, как
     * у реального студента после нескольких «не продлил».
     */
    private function plainDebt(User $user, bool $withFulfilledHistory = false): Course
    {
        $course = Course::factory()->create(['is_active' => true, 'title' => 'Синтаксис санскрита']);
        CourseBlock::factory()->for($course)->create(['number' => 1]);
        CourseBlock::factory()->for($course)->current()->create(['number' => 2]);

        Payment::create([
            'user_id' => $user->id, 'course_id' => $course->id,
            'amount' => 4800, 'tariff' => 'block_1', 'status' => 'paid',
            'start_block' => 1, 'end_block' => 1, 'is_conditional' => false,
        ]);

        Tariff::create([
            'course_id' => $course->id, 'title' => 'Блок 2', 'type' => 'block',
            'block_number' => 2, 'price' => 4800, 'is_active' => true,
        ]);

        if ($withFulfilledHistory) {
            foreach ([2, 1] as $monthsAgo) {
                PaymentPromise::create([
                    'user_id' => $user->id, 'course_id' => $course->id,
                    'promised_at' => now()->subMonths($monthsAgo)->toDateString(),
                    'amount' => 4800,
                    'status' => PaymentPromise::STATUS_FULFILLED,
                ]);
            }
        }

        return $course;
    }

    private function deferUrl(Course $course): string
    {
        return route('student.debt.course.self-defer', $course);
    }

    /** @test */
    public function flag_off_hides_control_and_post_returns_404(): void
    {
        config(['features.student_self_deferral' => false]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertDontSee('Отсрочить платёж')
            ->assertDontSee('debt-self-defer', false);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertNotFound();

        $this->assertSame(0, PaymentPromise::where('user_id', $user->id)->count());
    }

    /** @test */
    public function flag_on_renders_control_on_hybrid_access_and_classic_dashboard(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);

        $hybrid = $this->actingAs($user)->get(route('student.access'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="debt-self-defer"', $hybrid);
        $this->assertStringContainsString('Отсрочить платёж', $hybrid);
        $this->assertStringContainsString('action="'.$this->deferUrl($course).'"', $hybrid);
        $this->assertStringContainsString('name="new_date"', $hybrid);
        $this->assertStringContainsString('min="2026-12-24"', $hybrid);
        $this->assertStringContainsString('max="2027-01-06"', $hybrid);
        $this->assertStringContainsString('value="2026-12-30"', $hybrid);

        config(['features.cabinet_hybrid' => false]);
        $classic = $this->actingAs($user)->get(route('student.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="debt-self-defer"', $classic);
        $this->assertStringContainsString('action="'.$this->deferUrl($course).'"', $classic);
        $this->assertStringContainsString('name="new_date"', $classic);
    }

    /** @test */
    public function self_defer_creates_single_promise_for_full_debt_and_consumes_the_move(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user, withFulfilledHistory: true);

        // Два старых fulfilled-одиночки — ещё не рассрочка; новый плоский долг
        // должен остаться одиночным.
        $before = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertFalse($before->has_arrangement);
        $this->assertFalse($before->is_installment, 'Старые fulfilled-одиночки не делают новый долг рассрочкой.');
        $this->assertFalse(app(DebtPaymentResolver::class)->optionsFor($before, $user)['self_defer'] === null);

        $response = $this->actingAs($user)
            ->from(route('student.access'))
            ->post($this->deferUrl($course), ['new_date' => '2027-01-05']);

        $response->assertRedirect(route('student.access').'#debt-course-'.$course->id);
        $response->assertSessionHas('success');

        $promise = PaymentPromise::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', PaymentPromise::STATUS_ACTIVE)
            ->sole();

        $this->assertSame('4800.00', $promise->amount);
        $this->assertSame('2027-01-05', $promise->promised_at->toDateString());
        $this->assertNotNull($promise->student_rescheduled_at);
        $this->assertStringContainsString('самостоятельно', (string) $promise->note);
        $this->assertSame(PaymentPromise::SOURCE_STUDENT_SELF_DEFERRAL, $promise->source);
        $this->assertSame(0, Payment::where('user_id', $user->id)->where('is_conditional', true)->count());

        $after = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertTrue($after->has_arrangement);
        $this->assertFalse($after->is_installment, 'Один активный взнос — не рассрочка, даже при старой истории.');

        $html = $this->actingAs($user)->get(route('student.access'))->assertOk()->getContent();
        $this->assertStringContainsString('Оплата до 05.01.2027', $html);
        $this->assertStringContainsString('data-testid="debt-promise-date"', $html);
        $this->assertStringNotContainsString('data-testid="debt-self-defer"', $html);
        $this->assertStringNotContainsString('Перенести дату', $html);

        // Повторная попытка (двойной клик/вторая вкладка) не создаёт второе обещание.
        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2027-01-06'])
            ->assertRedirect(route('student.access').'#debt-course-'.$course->id)
            ->assertSessionHas('error');

        $this->assertSame(1, PaymentPromise::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', PaymentPromise::STATUS_ACTIVE)
            ->count());
    }

    /** @test */
    public function dates_are_limited_to_tomorrow_through_14_days_ahead(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);

        foreach (['2026-12-22', '2026-12-23', '2027-01-07'] as $badDate) {
            $this->actingAs($user)
                ->post($this->deferUrl($course), ['new_date' => $badDate])
                ->assertRedirect(route('student.access').'#debt-course-'.$course->id)
                ->assertSessionHas('error');
        }

        $this->assertSame(0, PaymentPromise::where('user_id', $user->id)->count());

        // Последняя разрешённая дата — ровно сегодня + 14.
        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2027-01-06'])
            ->assertSessionHas('success');

        $promise = PaymentPromise::where('user_id', $user->id)->sole();
        $this->assertSame('2027-01-06', $promise->promised_at->toDateString());
    }

    /** @test */
    public function old_fulfilled_installment_group_does_not_make_new_flat_debt_an_installment(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);
        $group = (string) Str::uuid();

        foreach ([3, 2] as $monthsAgo) {
            PaymentPromise::create([
                'user_id' => $user->id, 'course_id' => $course->id,
                'promised_at' => now()->subMonths($monthsAgo)->toDateString(),
                'amount' => 2400,
                'status' => PaymentPromise::STATUS_FULFILLED,
                'installment_group_id' => $group,
            ]);
        }

        $before = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertFalse($before->has_arrangement);
        $this->assertFalse($before->is_installment, 'Оплаченная старая группа — не рассрочка нового долга.');

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertSessionHas('success');

        $after = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertTrue($after->has_arrangement);
        $this->assertFalse($after->is_installment);

        $html = $this->actingAs($user)->get(route('student.access'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="debt-promise-date"', $html);
        $this->assertStringNotContainsString('data-testid="installment-schedule"', $html);
        $this->assertStringContainsString('Оплата до 30.12.2026', $html);
    }

    /** @test */
    public function unreliable_student_cannot_self_defer(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create(['is_unreliable' => true]);
        $course = $this->plainDebt($user);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertDontSee('debt-self-defer', false);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertRedirect(route('student.access').'#debt-course-'.$course->id)
            ->assertSessionHas('error');

        $this->assertSame(0, PaymentPromise::where('user_id', $user->id)->count());
    }

    /** @test */
    public function multi_block_flat_debt_does_not_get_self_defer(): void
    {
        // Одиночное обещание платится как ОДИН блок (resolveKeyAndBlocks →
        // blocksToOpen=1): многоблочный долг так отсрочить нельзя, иначе
        // оплата полной суммы открыла бы только первый блок.
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();

        $course = Course::factory()->create(['is_active' => true, 'title' => 'Синтаксис санскрита']);
        CourseBlock::factory()->for($course)->create(['number' => 1]);
        CourseBlock::factory()->for($course)->create(['number' => 2]);
        CourseBlock::factory()->for($course)->current()->create(['number' => 3]);

        Payment::create([
            'user_id' => $user->id, 'course_id' => $course->id,
            'amount' => 4000, 'tariff' => 'block_1', 'status' => 'paid',
            'start_block' => 1, 'end_block' => 1, 'is_conditional' => false,
        ]);
        Tariff::create([
            'course_id' => $course->id, 'title' => 'Блок 2', 'type' => 'block',
            'block_number' => 2, 'price' => 4000, 'is_active' => true,
        ]);
        Tariff::create([
            'course_id' => $course->id, 'title' => 'Блок 3', 'type' => 'block',
            'block_number' => 3, 'price' => 5000, 'is_active' => true,
        ]);

        $debt = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertSame([2, 3], $debt->debt_block_numbers);
        $this->assertNull(app(DebtPaymentResolver::class)->optionsFor($debt, $user)['self_defer']);

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertDontSee('debt-self-defer', false);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertRedirect(route('student.access').'#debt-course-'.$course->id)
            ->assertSessionHas('error');

        $this->assertSame(0, PaymentPromise::where('user_id', $user->id)->count());
    }

    /** @test */
    public function self_defer_amount_uses_the_real_block_price_with_personal_discount(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);

        // Персональная скидка 50%: DebtorsReport::computeDebtAmount её не видит
        // (debt_amount остаётся 4800), а checkout считает 2400 через
        // Tariff::calculateFinalPriceForUser. Обещание обязано фиксировать
        // именно цену checkout'а.
        StudentDiscount::create([
            'user_id' => $user->id, 'course_id' => $course->id,
            'block_number' => 2, 'type' => StudentDiscount::TYPE_PERCENT,
            'value' => 50, 'is_active' => true,
        ]);

        $debt = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $opts = app(DebtPaymentResolver::class)->optionsFor($debt, $user);
        $this->assertSame(2400.0, $opts['blocks'][0]['amount']);
        $this->assertSame(2400.0, $opts['self_defer']['amount']);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertSessionHas('success');

        $promise = PaymentPromise::where('user_id', $user->id)->where('status', PaymentPromise::STATUS_ACTIVE)->sole();
        $this->assertSame('2400.00', $promise->amount);
    }

    /** @test */
    public function club_gate_hides_and_rejects_self_defer(): void
    {
        config([
            'features.student_self_deferral' => true,
            'features.buhler_block_club_gate' => true,
            'features.debt_pay_per_block' => true,
            'membership.buhler_block_gate.min_block' => 13,
            'membership.buhler_block_gate.deadline' => '2026-12-19 23:59:59',
        ]);
        $user = User::factory()->create();

        $course = Course::factory()->create([
            'slug' => BuhlerLessonPages::COURSE_SLUG,
            'is_active' => true,
            'title' => 'Грамматика по Бюлеру',
        ]);
        for ($n = 1; $n <= 13; $n++) {
            CourseBlock::factory()->for($course)->create(['number' => $n, 'is_current' => $n === 13]);
            if ($n < 13) {
                Payment::create([
                    'user_id' => $user->id, 'course_id' => $course->id,
                    'amount' => 8000, 'tariff' => 'block_'.$n, 'status' => 'paid',
                    'start_block' => $n, 'end_block' => $n, 'is_conditional' => false,
                ]);
            }
        }
        Tariff::create([
            'course_id' => $course->id, 'title' => 'Блок 13', 'type' => 'block',
            'block_number' => 13, 'price' => 8000, 'is_active' => true,
        ]);

        $debt = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertSame([13], $debt->debt_block_numbers);
        $opts = app(DebtPaymentResolver::class)->optionsFor($debt, $user);
        $this->assertNotNull($opts['club_gate']);
        $this->assertNull($opts['self_defer'], 'Закрытый клубным гейтом блок нельзя отсрочить в обход гейта.');

        $this->actingAs($user)->get(route('student.access'))
            ->assertOk()
            ->assertSee('debt-club-gate', false)
            ->assertDontSee('debt-self-defer', false);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertSessionHas('error');

        $this->assertSame(0, PaymentPromise::where('user_id', $user->id)->count());
    }

    /** @test */
    public function open_pending_checkout_for_the_same_block_blocks_self_defer(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);

        // Старый pending на тот же блок: даже если ссылка уже не кликается,
        // окно legacy_pending_days (30 дней) считает её живой — не даём
        // создать второе обещание поверх возможной оплаты.
        Payment::create([
            'user_id' => $user->id, 'course_id' => $course->id,
            'amount' => 4800, 'tariff' => 'block_2', 'status' => 'pending',
            'start_block' => 2, 'end_block' => 2, 'is_conditional' => false,
            'created_at' => now()->subDays(5),
        ]);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertRedirect(route('student.access').'#debt-course-'.$course->id)
            ->assertSessionHas('error');

        $this->assertSame(0, PaymentPromise::where('user_id', $user->id)->count());
    }

    /** @test */
    public function pending_checkout_for_an_older_block_does_not_block_self_defer(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);

        // Старый pending на уже оплаченный блок №1 (как у реального студента
        // после прошлых оплат) не должен мешать отсрочить текущий блок №2.
        Payment::create([
            'user_id' => $user->id, 'course_id' => $course->id,
            'amount' => 4800, 'tariff' => 'block_1', 'status' => 'pending',
            'start_block' => 1, 'end_block' => 1, 'is_conditional' => false,
            'created_at' => now()->subDays(12),
        ]);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertSessionHas('success');

        $this->assertSame(1, PaymentPromise::where('user_id', $user->id)->where('status', PaymentPromise::STATUS_ACTIVE)->count());
    }

    /** @test */
    public function ordinary_checkout_after_self_defer_is_refused_and_never_creates_a_second_charge(): void
    {
        config(['features.student_self_deferral' => true]);
        Queue::fake();
        Mail::fake();
        MarketingSetting::flushCached();
        Http::fake();

        $user = User::factory()->create();
        $course = $this->plainDebt($user);
        $group = Group::create(['name' => 'G-self-defer']);
        $course->groups()->attach($group->id);
        $tariff = Tariff::where('course_id', $course->id)->where('block_number', 2)->firstOrFail();

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertSessionHas('success');

        $paymentsBefore = Payment::where('user_id', $user->id)->count();

        $this->actingAs($user)
            ->post(route('payment.create'), [
                'tariff_id' => $tariff->id,
                'oferta_accepted' => '1',
                'pd_consent' => '1',
            ])
            ->assertSessionHasErrors('tariff_id');

        $this->assertSame($paymentsBefore, Payment::where('user_id', $user->id)->count());
        Http::assertNothingSent();
    }

    /** @test */
    public function flat_debt_without_exact_amount_gets_no_self_defer(): void
    {
        config(['features.student_self_deferral' => true]);
        $user = User::factory()->create();
        $course = $this->plainDebt($user);

        Tariff::where('course_id', $course->id)->update(['is_active' => false]);

        $debt = app(StudentDebtsService::class)->forUser($user)->firstWhere('course_id', $course->id);
        $this->assertNotNull($debt);
        $this->assertNull(app(DebtPaymentResolver::class)->optionsFor($debt, $user)['self_defer']);

        $this->actingAs($user)
            ->post($this->deferUrl($course), ['new_date' => '2026-12-30'])
            ->assertRedirect(route('student.access').'#debt-course-'.$course->id)
            ->assertSessionHas('error');

        $this->assertSame(0, PaymentPromise::where('user_id', $user->id)->count());
    }
}
