<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CourseBlock;
use App\Models\PaymentPromise;
use App\Models\Tariff;
use App\Models\User;
use App\Services\Checkout\BuhlerBlockClubGate;
use Illuminate\Support\Collection;

/**
 * Превращает строку долга из StudentDebtsService::forUser() в конкретные
 * «варианты оплаты» для кнопки «Оплатить» в кабинете студента (self-service).
 *
 * Ничего не создаёт и не пишет — только считает и маршрутизирует. Реальные
 * платежи создают штатный CheckoutController (плоский долг «не продлил») или
 * DebtPaymentController (согласованная рассрочка/обещание).
 *
 * Решения MG 04-07-2026 (docs/debtor-self-service-spec.md):
 *  - плоский долг → сопоставление с существующими тарифами (full / block_N),
 *    fallback на поблочные ссылки; ничего нового в платёжном пути;
 *  - рассрочка → внести следующий платёж по графику ИЛИ погасить всё сразу.
 */
class DebtPaymentResolver
{
    /** На сколько дней вперёд студент может сам отсрочить платёж по плоскому долгу. */
    public const SELF_DEFER_MAX_DAYS = 14;

    /** Дата по умолчанию в форме отсрочки (пользователь может её изменить). */
    private const SELF_DEFER_DEFAULT_DAYS = 7;

    /**
     * @param  object  $debt  строка из StudentDebtsService::forUser()
     * @return array{
     *   type: 'arrangement'|'tariff'|'none',
     *   next?: array{amount: float|null, url: string, promise_id: int, overdue: bool}|null,
     *   whole?: array{amount: float|null, url: string}|null,
     *   installment?: bool,
     *   full?: array{title: string, url: string}|null,
     *   blocks?: list<array{number: int, title: string, url: string, amount: float}>,
     *   unpriced_blocks?: list<int>,
     *   club_gate?: array{message: string, url: string, blocks: list<int>, whole: bool}|null,
     *   self_defer?: array{url: string, amount: float, min_date: string, max_date: string, default_date: string}|null,
     * }
     */
    public function optionsFor(object $debt, ?User $user = null): array
    {
        // Договорённость (обещание/рассрочка) — платим согласованную сумму, а не
        // цену тарифа: она часто со скидкой куратора. Это приоритетная ветка:
        // если есть непогашенное обещание, ведём студента по нему.
        if (! empty($debt->has_arrangement)) {
            return $this->arrangementOptions($debt);
        }

        // Долг «не продлил» без договорённости — штатный чекаут по тарифам.
        return $this->tariffOptions($debt, $user);
    }

    /**
     * @return array{type: 'arrangement', next: array|null, whole: array|null, installment: bool}
     */
    private function arrangementOptions(object $debt): array
    {
        /** @var Collection<int, PaymentPromise> $promises */
        $promises = $debt->promises ?? collect();

        $unmet = $promises
            ->filter(fn (PaymentPromise $p) => $p->isUnmet())
            ->sortBy('promised_at')
            ->values();

        $isInstallment = (bool) ($debt->is_installment ?? false);

        // «Следующий платёж» — ближайшее непогашенное обещание графика.
        $nextPromise = $unmet->first();
        $next = null;
        if ($nextPromise instanceof PaymentPromise) {
            $amount = $nextPromise->amount !== null
                ? (float) $nextPromise->amount
                : ($debt->debt_amount !== null ? (float) $debt->debt_amount : null);

            $next = [
                'amount' => $amount,
                'url' => route('student.debt.promise.pay', $nextPromise),
                'promise_id' => $nextPromise->id,
                'overdue' => $nextPromise->isOverdueOrExpired(),
            ];
        }

        // «Погасить всё» — суммарный остаток по графику. Для одиночного обещания
        // совпадает с «next», поэтому показываем отдельно только для рассрочки.
        $whole = null;
        if ($isInstallment && $unmet->count() > 1) {
            $wholeAmount = $debt->plan_remaining !== null
                ? (float) $debt->plan_remaining
                : ($debt->debt_amount !== null ? (float) $debt->debt_amount : null);

            $whole = [
                'amount' => $wholeAmount,
                'url' => route('student.debt.course.pay-all', $debt->course_id),
            ];
        }

        // Перенос даты: доступен на ближайшем непогашенном обещании, если студент
        // ещё не переносил его сам.
        $reschedule = null;
        if ($nextPromise instanceof PaymentPromise && $nextPromise->student_rescheduled_at === null) {
            $reschedule = [
                'promise_id' => $nextPromise->id,
                'url' => route('student.debt.promise.reschedule', $nextPromise),
                'current_date' => $nextPromise->promised_at?->format('Y-m-d'),
            ];
        }

        return [
            'type' => 'arrangement',
            'next' => $next,
            'whole' => $whole,
            'installment' => $isInstallment,
            // Кастомная частичная оплата постит сюда с полем amount (границы —
            // [next_amount, remaining]); прана — опциональным prana_amount.
            'pay_all_url' => route('student.debt.course.pay-all', $debt->course_id),
            'next_amount' => $next['amount'] ?? null,
            'remaining' => $whole['amount'] ?? ($next['amount'] ?? null),
            'reschedule' => $reschedule,
        ];
    }

    /**
     * @return array{type: 'tariff'|'none', full: array|null, blocks: list<array>, unpriced_blocks: list<int>, bundle: array|null, club_gate: array|null}
     */
    private function tariffOptions(object $debt, ?User $user = null): array
    {
        $courseId = (int) $debt->course_id;
        /** @var list<int> $debtBlocks */
        $debtBlocks = array_values(array_map('intval', $debt->debt_block_numbers ?? []));

        if (empty($debtBlocks)) {
            return ['type' => 'none', 'full' => null, 'blocks' => [], 'unpriced_blocks' => [], 'bundle' => null, 'club_gate' => null];
        }

        $tariffs = Tariff::query()
            ->where('course_id', $courseId)
            ->where('is_active', true)
            ->get();

        // 17-12-2026: гейт BuhlerBlockClubGate (блок 13+ Бюлера — только после
        // оплаченной «Шикши»/«Ария»). Ссылки из full/bundle/blocks не прячем —
        // напоминания и бот поддержки шлют их студенту, а отказ показывает
        // чекаут, — но кабинету передаём, какие тарифы закрыты, чтобы вывести
        // пояснение вместо кнопки, которая «просто перезагружает страницу».
        $gate = app(BuhlerBlockClubGate::class);
        $tariffs->loadMissing('course');
        $gateMessage = null;
        $gated = function (Tariff $tariff) use ($gate, $user, &$gateMessage): bool {
            $refusal = $gate->refusal($user, $tariff);
            if ($refusal !== null) {
                $gateMessage ??= $refusal;

                return true;
            }

            return false;
        };
        $gateBlocks = [];
        $gateWhole = false;

        // «Полный курс» предлагаем только когда студент должен ВЕСЬ курс (классика
        // «без оплат»): иначе full переплачивает за уже оплаченные блоки. Считаем
        // «весь курс» = число блоков долга совпадает с числом блоков курса.
        // Прямой count вместо relation — не зависим от eager-load / preventLazyLoading.
        $courseBlockCount = CourseBlock::where('course_id', $courseId)->count();
        $full = null;
        if ($courseBlockCount > 0 && count($debtBlocks) >= $courseBlockCount) {
            $fullTariff = $tariffs->first(fn (Tariff $t) => $t->accessKey() === 'full');
            if ($fullTariff instanceof Tariff) {
                $full = [
                    'title' => (string) $fullTariff->title,
                    'url' => route('checkout.show', $fullTariff),
                ];
                $gateWhole = $gated($fullTariff);
            }
        }

        // Поблочно: для каждого неоплаченного блока ищем активный тариф целого
        // блока (block_N). Половинные (block_N_hH) в Phase 1 не собираем.
        $blockOptions = [];
        $unpriced = [];
        $bundleGross = 0.0;
        $bundlePrepaid = 0.0;
        foreach ($debtBlocks as $n) {
            $tariff = $tariffs->first(fn (Tariff $t) => $t->type === 'block'
                && (int) $t->block_number === $n
                && $t->block_half === null);

            if ($tariff instanceof Tariff) {
                $blockAmount = (float) $tariff->calculateFinalPriceForUser($user);
                $blockOptions[] = [
                    'number' => $n,
                    'title' => (string) $tariff->title,
                    'url' => route('checkout.show', $tariff),
                    'amount' => $blockAmount,
                ];
                // Предоплата курса одна: в сумму бандла она входит один раз,
                // а не из цены каждого блока (DebtorsReport::computeDebtAmount).
                $bundleGross += max(0.0, $tariff->priceAfterDiscountForUser($user) - $tariff->upgradeCreditForUser($user));
                $bundlePrepaid = $user instanceof User ? $tariff->prepaidCreditForUser($user) : 0.0;
                if ($gated($tariff)) {
                    $gateBlocks[] = $n;
                }
            } else {
                $unpriced[] = $n;
            }
        }

        // Бандл: один платёж на весь плоский многоблочный долг, когда все блоки
        // имеют тариф и их ≥2 (и это не «весь курс» с тарифом full).
        //  1) есть заведённый bundle-тариф на диапазон, покрывающий долг → штатный
        //     чекаут по нему (цена и ключ — из тарифа, как у поблочных кнопок);
        //  2) иначе fallback на старый одноразовый путь pay-bundle (сумма = сумма
        //     поблочных цен), чтобы кнопка «Оплатить всё» не пропала до заведения
        //     тарифа-бандла.
        $bundle = null;
        if ($full === null && empty($unpriced) && count($blockOptions) >= 2) {
            $min = min($debtBlocks);
            $max = max($debtBlocks);
            $bundleTariff = $tariffs->first(fn (Tariff $t) => $t->type === 'bundle'
                && $t->start_block !== null
                && $t->end_block !== null
                && (int) $t->start_block <= $min
                && (int) $t->end_block >= $max);

            if ($bundleTariff instanceof Tariff) {
                $bundle = [
                    'amount' => (float) $bundleTariff->calculateFinalPriceForUser($user),
                    'url' => route('checkout.show', $bundleTariff),
                    'method' => 'GET',
                ];
                $gateWhole = $gated($bundleTariff) || $gateWhole;
            } else {
                $bundleApplied = min($bundlePrepaid, $bundleGross);
                $bundle = [
                    'amount' => max(0.0, $bundleGross - $bundleApplied),
                    'url' => route('student.debt.course.pay-bundle', $courseId),
                    'method' => 'POST',
                ];
                // Фолбэк собирает цену из тех же блоковых тарифов: закрыт гейтом,
                // если закрыт хотя бы один блок долга.
                $gateWhole = $gateWhole || $gateBlocks !== [];
            }
        }

        $type = ($full !== null || ! empty($blockOptions)) ? 'tariff' : 'none';

        $clubGate = null;
        if ($gateBlocks !== [] || $gateWhole) {
            $clubGate = [
                'message' => (string) $gateMessage,
                'url' => route('membership.landing'),
                'blocks' => $gateBlocks,
                'whole' => $gateWhole,
            ];
        }

        // Самостоятельная отсрочка плоского долга: только для тарифного
        // долга за ОДИН блок (оплата одиночного обещания открывает ровно один
        // блок; многоблочный долг — через бандл/куратора), только когда есть
        // реальный block-тариф (его цена — ровно то, что заплатит checkout:
        // персональная скидка, докупка и депозит уже учтены в
        // calculateFinalPriceForUser; debt_amount эти скидки не видит), без
        // активного обещания и клубного гейта, не для «неблагонадёжных».
        // Создаёт обещание контроллер — резолвер только показывает форму.
        $selfDefer = null;
        $selfDeferAmount = count($blockOptions) === 1 ? (float) $blockOptions[0]['amount'] : 0.0;
        if (config('features.student_self_deferral')
            && $type === 'tariff'
            && count($debtBlocks) === 1
            && count($blockOptions) === 1
            && $clubGate === null
            && ! ($user?->is_unreliable ?? false)
            && $selfDeferAmount > 0) {
            $today = now()->startOfDay();
            $selfDefer = [
                'url' => route('student.debt.course.self-defer', $courseId),
                'amount' => $selfDeferAmount,
                'min_date' => $today->copy()->addDay()->toDateString(),
                'max_date' => $today->copy()->addDays(self::SELF_DEFER_MAX_DAYS)->toDateString(),
                'default_date' => $today->copy()->addDays(self::SELF_DEFER_DEFAULT_DAYS)->toDateString(),
            ];
        }

        return [
            'type' => $type,
            'full' => $full,
            'blocks' => $blockOptions,
            'unpriced_blocks' => $unpriced,
            'bundle' => $bundle,
            'club_gate' => $clubGate,
            'self_defer' => $selfDefer,
        ];
    }

    /**
     * Цена запасного бандла: скидка и докупка по каждому блоку, предоплата курса один раз.
     *
     * @param  list<int>  $blockNumbers
     * @return array{amount: float, deposit_credit_applied: float, unpriced: list<int>, tariffs: list<Tariff>}
     */
    public function bundleQuote(User $user, int $courseId, array $blockNumbers): array
    {
        $gross = 0.0;
        $prepaid = 0.0;
        $unpriced = [];
        $quoted = [];

        foreach ($blockNumbers as $n) {
            $tariff = Tariff::query()
                ->with('course')
                ->where('course_id', $courseId)
                ->where('is_active', true)
                ->where('type', 'block')
                ->where('block_number', $n)
                ->whereNull('block_half')
                ->first();

            if (! $tariff instanceof Tariff) {
                $unpriced[] = $n;

                continue;
            }

            $quoted[] = $tariff;
            $gross += max(0.0, $tariff->priceAfterDiscountForUser($user) - $tariff->upgradeCreditForUser($user));
            $prepaid = $tariff->prepaidCreditForUser($user);
        }

        $applied = $unpriced === [] ? min($prepaid, $gross) : 0.0;

        return [
            'amount' => max(0.0, $gross - $applied),
            'deposit_credit_applied' => $applied,
            'unpriced' => $unpriced,
            'tariffs' => $quoted,
        ];
    }
}
