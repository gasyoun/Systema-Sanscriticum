<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Tariff;
use App\Models\TariffForeignPrice;
use App\Models\User;
use App\Services\CurrencyRateProvider;
use App\Services\Payments\PaypalForeignPriceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * H8796 (рулинг MG 03-12-2026) — квартальные (−5%) и годовые (−15%) тарифы
 * для длинных («вечных») курсов школы, с гейтом права на скидку по активной
 * подписке (≥ 2 000 ₽/мес «Шикша» → −5%, ≥ 5 000 ₽/мес «Арий» → −15%) и
 * расчётом EUR-цен для пейлистов с обычным округлением вверх (ceil).
 */
final class LongCourseTermCatalog
{
    public const TERM_MONTHS = [1, 3, 12];

    public function __construct(
        private readonly ClubEntitlement $entitlement,
        private readonly CurrencyRateProvider $rates,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('features.long_course_term_tariffs', false);
    }

    public function isLongCourse(?Course $course): bool
    {
        if (! $course instanceof Course) {
            return false;
        }

        if (! $course->is_active || ! $course->is_visible || $course->is_completed) {
            return false;
        }

        return $this->familyKeyForSlug((string) $course->slug) !== null;
    }

    public function familyKeyForSlug(string $slug): ?string
    {
        $slug = mb_strtolower($slug);
        foreach ((array) config('long_courses.courses', []) as $key => $spec) {
            $excludes = array_map('mb_strtolower', (array) ($spec['exclude_slugs'] ?? []));
            if (in_array($slug, $excludes, true)) {
                continue;
            }

            $exacts = array_map('mb_strtolower', (array) ($spec['exact_slugs'] ?? []));
            if (in_array($slug, $exacts, true)) {
                return (string) $key;
            }

            foreach ((array) ($spec['slug_prefixes'] ?? []) as $prefix) {
                if ($prefix !== '' && str_starts_with($slug, mb_strtolower((string) $prefix))) {
                    return (string) $key;
                }
            }
        }

        return null;
    }

    /**
     * Все активные видимые длинные курсы с хотя бы одним активным целым блочным тарифом.
     *
     * @return Collection<int, Course>
     */
    public function matchingCourses(): Collection
    {
        return Course::query()
            ->where('is_active', true)
            ->where('is_visible', true)
            ->where(function ($q): void {
                $q->where('is_completed', false)->orWhereNull('is_completed');
            })
            ->whereHas('tariffs', fn ($q) => $q
                ->where('is_active', true)
                ->where('type', 'block')
                ->whereNull('block_half'))
            ->with(['tariffs' => fn ($q) => $q->orderBy('id'), 'blocks'])
            ->orderBy('id')
            ->get()
            ->filter(fn (Course $course): bool => $this->isLongCourse($course))
            ->values();
    }

    public function anchorBlockNumber(Course $course): int
    {
        $current = $course->currentBlock()?->number;
        if ($current !== null && $current > 0) {
            return (int) $current;
        }

        $minBlock = $course->tariffs()
            ->where('is_active', true)
            ->where('type', 'block')
            ->whereNull('block_half')
            ->min('block_number');

        return $minBlock !== null ? max(1, (int) $minBlock) : 1;
    }

    public function baseBlockTariff(Course $course): ?Tariff
    {
        $anchor = $this->anchorBlockNumber($course);

        $blocks = $course->tariffs
            ->where('is_active', true)
            ->where('type', 'block')
            ->whereNull('block_half');

        return $blocks->firstWhere('block_number', $anchor)
            ?? $blocks->sortBy('block_number')->first();
    }

    public function termMonthsFor(Tariff $tariff): ?int
    {
        $tariff->loadMissing('course');
        if (! $this->isLongCourse($tariff->course)) {
            return null;
        }

        if ($tariff->type === 'block' && $tariff->block_half === null) {
            return 1;
        }

        if ($tariff->type === 'bundle' && $tariff->start_block !== null && $tariff->end_block !== null) {
            $span = (int) $tariff->end_block - (int) $tariff->start_block + 1;
            if (in_array($span, [3, 12], true)) {
                return $span;
            }
        }

        return null;
    }

    public function termDiscountPercentForUser(Tariff $tariff, ?User $user): int
    {
        if (! $this->enabled() || ! $user instanceof User) {
            return 0;
        }

        $months = $this->termMonthsFor($tariff);
        if (! in_array($months, [3, 12], true)) {
            return 0;
        }

        $tier = $this->entitlement->activeTierFor($user);
        $minMonthlyPrice = (int) config("long_courses.terms.{$months}.min_monthly_price", 0);

        if ($tier instanceof MembershipTier && $tier->monthlyPrice() >= $minMonthlyPrice) {
            return (int) config("long_courses.terms.{$months}.discount_percent", 0);
        }

        return 0;
    }

    /**
     * @return array{
     *     is_term_tariff: bool,
     *     term_months: ?int,
     *     eligible_percent: int,
     *     required_percent: int,
     *     required_tier_label: ?string,
     *     required_min_price: int,
     *     active_tier: ?MembershipTier,
     *     hint: ?string
     * }
     */
    public function discountContextFor(Tariff $tariff, ?User $user): array
    {
        $months = $this->termMonthsFor($tariff);
        $activeTier = $user instanceof User ? $this->entitlement->activeTierFor($user) : null;

        if ($months === null) {
            return [
                'is_term_tariff' => false,
                'term_months' => null,
                'eligible_percent' => 0,
                'required_percent' => 0,
                'required_tier_label' => null,
                'required_min_price' => 0,
                'active_tier' => $activeTier,
                'hint' => null,
            ];
        }

        $spec = (array) config("long_courses.terms.{$months}", []);
        $requiredPercent = (int) ($spec['discount_percent'] ?? 0);
        $requiredMinPrice = (int) ($spec['min_monthly_price'] ?? 0);
        $requiredTierLabel = isset($spec['tier_label']) ? (string) $spec['tier_label'] : null;
        $eligiblePercent = $this->termDiscountPercentForUser($tariff, $user);

        $hint = null;
        if ($requiredPercent > 0 && $eligiblePercent === 0 && $requiredTierLabel !== null) {
            $hint = sprintf(
                'Скидка −%d%% доступна при активной подписке «%s» (от %s ₽/мес)',
                $requiredPercent,
                $requiredTierLabel,
                number_format($requiredMinPrice, 0, '.', ' '),
            );
        }

        return [
            'is_term_tariff' => true,
            'term_months' => $months,
            'eligible_percent' => $eligiblePercent,
            'required_percent' => $requiredPercent,
            'required_tier_label' => $requiredTierLabel,
            'required_min_price' => $requiredMinPrice,
            'active_tier' => $activeTier,
            'hint' => $hint,
        ];
    }

    /**
     * @return list<array{
     *     months: int,
     *     tariff_id: int,
     *     label: string,
     *     blocks_label: string,
     *     base_price: float,
     *     final_price: float,
     *     base_price_formatted: string,
     *     final_price_formatted: string,
     *     discount_percent: int,
     *     has_discount: bool,
     *     required_percent: int,
     *     required_tier_label: ?string,
     *     required_min_price: int,
     *     eligible: bool,
     *     hint: ?string,
     *     checkout_url: string,
     *     cta: string,
     *     active: bool
     * }>
     */
    public function termOptionsForCourse(
        Course $course,
        ?User $user,
        bool $isGift = false,
        ?Tariff $selectedOneMonthTariff = null,
        ?int $activeTariffId = null,
    ): array {
        if (! $this->enabled() || ! $this->isLongCourse($course)) {
            return [];
        }

        $course->loadMissing(['tariffs' => fn ($q) => $q->where('is_active', true)->orderBy('id'), 'blocks']);
        $anchor = $this->anchorBlockNumber($course);

        $oneMonth = $selectedOneMonthTariff ?? $this->baseBlockTariff($course);
        $bundles = $course->tariffs
            ->where('is_active', true)
            ->where('type', 'bundle')
            ->filter(fn (Tariff $t): bool => $t->start_block !== null && $t->end_block !== null);

        $findBundle = static function (int $months) use ($bundles, $anchor): ?Tariff {
            $matching = $bundles->filter(fn (Tariff $t): bool => ((int) $t->end_block - (int) $t->start_block + 1) === $months);

            return $matching->firstWhere('start_block', $anchor) ?? $matching->first();
        };

        $map = [
            1 => $oneMonth,
            3 => $findBundle(3),
            12 => $findBundle(12),
        ];

        $options = [];
        foreach (self::TERM_MONTHS as $months) {
            $tariff = $map[$months] ?? null;
            if (! $tariff instanceof Tariff) {
                continue;
            }

            $spec = (array) config("long_courses.terms.{$months}", []);
            $ctx = $this->discountContextFor($tariff, $user);
            $basePrice = (float) $tariff->price;
            $finalPrice = $user instanceof User ? $tariff->calculateFinalPriceForUser($user) : $basePrice;
            $discountInfo = $user instanceof User ? $tariff->discountInfoForUser($user) : ['percent' => null];
            $effectivePercent = (int) ($discountInfo['percent'] ?? $ctx['eligible_percent']);

            $blocksLabel = $months === 1
                ? 'Блок '.($tariff->block_number ?? $anchor)
                : 'Блоки '.$tariff->start_block.'–'.$tariff->end_block;

            $options[] = [
                'months' => $months,
                'tariff_id' => (int) $tariff->id,
                'label' => (string) ($spec['label'] ?? "{$months} мес"),
                'blocks_label' => $blocksLabel,
                'base_price' => $basePrice,
                'final_price' => $finalPrice,
                'base_price_formatted' => number_format($basePrice, 0, '.', ' '),
                'final_price_formatted' => number_format($finalPrice, 0, '.', ' '),
                'discount_percent' => $effectivePercent,
                'has_discount' => $finalPrice < $basePrice,
                'required_percent' => $ctx['required_percent'],
                'required_tier_label' => $ctx['required_tier_label'],
                'required_min_price' => $ctx['required_min_price'],
                'eligible' => $ctx['required_percent'] === 0 || $ctx['eligible_percent'] > 0,
                'hint' => $ctx['hint'],
                'checkout_url' => $isGift
                    ? route('checkout.show', ['tariff' => $tariff, 'gift' => 1])
                    : route('checkout.show', $tariff),
                'cta' => (string) ($spec['cta'] ?? 'Оплатить'),
                'active' => $activeTariffId !== null && (int) $tariff->id === $activeTariffId,
            ];
        }

        return count($options) > 1 ? $options : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function termOptionsForTariff(Tariff $tariff, ?User $user, bool $isGift = false): array
    {
        $tariff->loadMissing('course');
        $course = $tariff->course;
        if (! $course instanceof Course || $this->termMonthsFor($tariff) === null) {
            return [];
        }

        $selectedOneMonth = ($tariff->type === 'block' && $tariff->block_half === null) ? $tariff : null;

        return $this->termOptionsForCourse($course, $user, $isGift, $selectedOneMonth, (int) $tariff->id);
    }

    /**
     * Идемпотентно создаёт/обновляет квартальный (3 мес) и годовой (12 мес)
     * bundle-тарифы и пересчитывает EUR-цены в tariff_foreign_prices с `ceil`.
     *
     * @return array{
     *     course_id: int,
     *     slug: string,
     *     title: string,
     *     anchor_block: int,
     *     block_price: float,
     *     fx_rate: ?float,
     *     tariffs: list<array{months:int,tariff_id:?int,action:string,start_block:int,end_block:int,rub_price:float,discounted_rub:float}>,
     *     eur_rows: list<array{tariff_id:?int,title:string,rub_price:float,eur_price:?float,action:string}>
     * }
     */
    public function ensureForCourse(Course $course, bool $apply = false, ?float $fxRate = null, ?Carbon $date = null): array
    {
        $date ??= now();
        $anchor = $this->anchorBlockNumber($course);
        $baseTariff = $this->baseBlockTariff($course);
        $blockPrice = $baseTariff instanceof Tariff ? (float) $baseTariff->price : 0.0;

        $tariffRows = [];
        $activeTariffsForEur = $course->tariffs()->where('is_active', true)->orderBy('id')->get()->keyBy('id');

        if ($blockPrice > 0) {
            foreach ([3, 12] as $months) {
                $start = $anchor;
                $end = $anchor + $months - 1;
                $fullPrice = round($blockPrice * $months, 2);
                $discountPct = (int) config("long_courses.terms.{$months}.discount_percent", 0);
                $discountedRub = round($fullPrice * (100 - $discountPct) / 100, 2);
                $defaultTitle = ($months === 3 ? 'Квартал · 3 месяца' : 'Год · 12 месяцев')." (блоки {$start}–{$end})";
                $defaultDesc = $months === 3
                    ? 'Оплата 3 блоков (квартал). Скидка 5% при активной подписке «Шикша» (от 2 000 ₽/мес).'
                    : 'Оплата 12 блоков (год). Скидка 15% при активной подписке «Арий» (от 5 000 ₽/мес).';

                $existing = $course->tariffs()
                    ->where('type', 'bundle')
                    ->whereNotNull('start_block')
                    ->whereNotNull('end_block')
                    ->get()
                    ->first(fn (Tariff $t): bool => ((int) $t->end_block - (int) $t->start_block + 1) === $months);

                if ($existing instanceof Tariff) {
                    $needsUpdate = ! $existing->is_active || abs((float) $existing->price - $fullPrice) >= 0.01;
                    $action = $needsUpdate ? ($apply ? 'updated' : 'would_update') : 'unchanged';

                    if ($apply && $needsUpdate) {
                        $existing->price = $fullPrice;
                        $existing->is_active = true;
                        $existing->save();
                    }

                    if ($existing->is_active || $apply) {
                        $activeTariffsForEur->put($existing->id, $existing);
                    }

                    $tariffRows[] = [
                        'months' => $months,
                        'tariff_id' => (int) $existing->id,
                        'action' => $action,
                        'start_block' => (int) $existing->start_block,
                        'end_block' => (int) $existing->end_block,
                        'rub_price' => $fullPrice,
                        'discounted_rub' => $discountedRub,
                    ];

                    continue;
                }

                $createdId = null;
                if ($apply) {
                    $created = Tariff::create([
                        'course_id' => $course->id,
                        'title' => $defaultTitle,
                        'type' => 'bundle',
                        'start_block' => $start,
                        'end_block' => $end,
                        'price' => $fullPrice,
                        'description' => $defaultDesc,
                        'is_active' => true,
                    ]);
                    $createdId = (int) $created->id;
                    $activeTariffsForEur->put($created->id, $created);
                }

                $tariffRows[] = [
                    'months' => $months,
                    'tariff_id' => $createdId,
                    'action' => $apply ? 'created' : 'would_create',
                    'start_block' => $start,
                    'end_block' => $end,
                    'rub_price' => $fullPrice,
                    'discounted_rub' => $discountedRub,
                ];
            }
        }

        $resolvedFx = $this->resolveEurFxRate($course, $fxRate, $date);
        $markup = (float) config('services.paypal.fixed_price_markup', 0.08);
        $eurRows = [];

        foreach ($activeTariffsForEur as $tariff) {
            $rub = (float) $tariff->price;
            $eur = ($resolvedFx !== null && $resolvedFx > 0)
                ? PaypalForeignPriceService::roundUpEurCeil(round($rub / $resolvedFx * (1 + $markup), 4))
                : null;

            if ($apply && $eur !== null) {
                TariffForeignPrice::query()->updateOrCreate(
                    ['tariff_id' => $tariff->id, 'currency' => 'EUR'],
                    ['price' => $eur, 'fx_rate' => $resolvedFx, 'computed_at' => $date],
                );
            }

            $eurRows[] = [
                'tariff_id' => (int) $tariff->id,
                'title' => (string) $tariff->title,
                'rub_price' => $rub,
                'eur_price' => $eur,
                'action' => $eur === null ? 'skipped_no_fx' : ($apply ? 'written' : 'dry_run'),
            ];
        }

        return [
            'course_id' => (int) $course->id,
            'slug' => (string) $course->slug,
            'title' => (string) $course->title,
            'anchor_block' => $anchor,
            'block_price' => $blockPrice,
            'fx_rate' => $resolvedFx,
            'tariffs' => $tariffRows,
            'eur_rows' => $eurRows,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function ensureAll(bool $apply = false, ?float $fxRate = null, ?Carbon $date = null): array
    {
        $reports = [];
        foreach ($this->matchingCourses() as $course) {
            $reports[] = $this->ensureForCourse($course, $apply, $fxRate, $date);
        }

        return $reports;
    }

    private function resolveEurFxRate(Course $course, ?float $explicitRate, Carbon $date): ?float
    {
        if ($explicitRate !== null && $explicitRate > 0) {
            return $explicitRate;
        }

        $live = $this->rates->rublesPerUnit('EUR', $date);
        if ($live !== null && $live > 0) {
            return $live;
        }

        $courseRate = TariffForeignPrice::query()
            ->where('currency', 'EUR')
            ->whereHas('tariff', fn ($q) => $q->where('course_id', $course->id))
            ->orderByDesc('computed_at')
            ->value('fx_rate');

        if ($courseRate !== null && (float) $courseRate > 0) {
            return (float) $courseRate;
        }

        $latestRate = TariffForeignPrice::query()
            ->where('currency', 'EUR')
            ->orderByDesc('computed_at')
            ->value('fx_rate');

        return $latestRate !== null && (float) $latestRate > 0 ? (float) $latestRate : null;
    }
}
