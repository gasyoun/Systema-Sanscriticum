<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\Tariff;
use App\Models\User;

/**
 * H8790 — утверждённое трёхплановое предложение кабинета (03-12-2026).
 *
 * Чандала = free, Шикша = club, Арий = top. Все сроки — по полному месячному
 * тарифу без сезонных скидок: Шикша 2 000 / 6 000 / 24 000 ₽, Арий
 * 5 000 / 15 000 / 60 000 ₽ за 1 / 3 / 12 мес.
 *
 * Контур ВЫКЛЮЧЕН по умолчанию (`features.membership_three_tier_offer`,
 * env MEMBERSHIP_THREE_TIER_OFFER). Пока флаг OFF, ни витрина, ни чекаут,
 * ни расчёт цены не меняются: источником остаются `membership.tiers.*` и
 * `membership.terms.*` как раньше.
 *
 * Тиры из `membership.offer_2026_12.coming_soon_tiers` (сейчас `top`,
 * «Арий») на витрине неактивны с плашкой «Скоро», а guardCheckout() отвечает
 * на их строку 409. Уже купленные права тира это не затрагивает.
 *
 * Цена и тир НИКОГДА не берутся из запроса клиента. Чекаут приходит только с
 * `tariff_id`; тир — из строки тарифа (`tariffs.membership_tier`), цена —
 * из строки тарифа и серверного расчёта. guardCheckout() ниже — серверный
 * отказ платить сумму, которая не совпадает с утверждённой сеткой (защита от
 * дрейфа строки в Filament, а не от подмены формы).
 */
final class ThreeTierOffer
{
    /** Подписи утверждённых планов. `free` — бесплатный, не продаётся. */
    public const LABELS = [
        'free' => 'Чандала',
        'club' => 'Шикша',
        'top' => 'Арий',
    ];

    /** Продаваемые тиры предложения. Остальные (basic/standard/professional) —
     *  отдельные архивные продукты, их продажа этим флагом не управляется. */
    public const SOLD_TIERS = ['club', 'top'];

    /** Тиры со статусом «Скоро» по умолчанию (переопределяется в
     *  config/membership.php → offer_2026_12.coming_soon_tiers). */
    public const COMING_SOON_TIERS = ['top'];

    /** Сроки предложения, месяцев. */
    public const TERMS = [1, 3, 12];

    public function enabled(): bool
    {
        return (bool) config('features.membership_three_tier_offer', false);
    }

    public function label(MembershipTier $tier): string
    {
        return (string) (self::LABELS[$tier->value] ?? $tier->value);
    }

    /**
     * Подписи для пользовательских поверхностей (апгрейд/кабинет). При
     * включённом предложении утверждённые имена (Чандала/Шикша/Арий) ложатся
     * поверх лестницы; тиры вне предложения (basic и архивные) не
     * переименовываются. Флаг OFF → массив возвращается байт-в-байт.
     *
     * @param  array<string, string>  $ladderLabels
     * @return array<string, string>
     */
    public function labelsOver(array $ladderLabels): array
    {
        if (! $this->enabled()) {
            return $ladderLabels;
        }

        return array_merge($ladderLabels, self::LABELS);
    }

    public function isSoldTier(MembershipTier $tier): bool
    {
        return in_array($tier->value, self::SOLD_TIERS, true);
    }

    /**
     * Тир, продажа которого ещё не открыта: на витрине карточка
     * неактивна и несёт плашку «Скоро», чекаут отвечает 409.
     */
    public function isComingSoon(MembershipTier $tier): bool
    {
        $tiers = (array) config('membership.offer_2026_12.coming_soon_tiers', self::COMING_SOON_TIERS);

        return in_array($tier->value, $tiers, true);
    }

    /**
     * H8790: гейтованные поверхности живут, пока живёт контур.
     * Продажу останавливает отдельный MEMBERSHIP_THREE_TIER_SALES — он не
     * трогает ни поверхности, ни уже выданные права.
     */
    public function surfacesVisibleFor(?User $user): bool
    {
        return $this->enabled()
            || (bool) config('features.membership_three_tier_surfaces', false);
    }

    /** Можно ли сейчас продавать планы предложения. */
    public function salesEnabled(): bool
    {
        return $this->enabled()
            && (bool) config('features.membership_three_tier_sales', true);
    }

    /**
     * Утверждённая цена за срок, рублей. NULL — тир/срок вне предложения.
     */
    public function priceFor(MembershipTier $tier, int $months): ?int
    {
        if (! $this->isSoldTier($tier) || ! in_array($months, self::TERMS, true)) {
            return null;
        }

        $price = config("membership.offer_2026_12.tiers.{$tier->value}.term_prices.{$months}");

        return $price === null ? null : (int) $price;
    }

    /**
     * Утверждённая цена для строки тарифа. NULL — обычный (не подписочный)
     * тариф либо подписочный тариф архивных продуктов.
     */
    public function approvedPriceFor(Tariff $tariff): ?int
    {
        if (! $tariff->membership_tier instanceof MembershipTier) {
            return null;
        }

        return $this->priceFor($tariff->membership_tier, (int) $tariff->membership_months);
    }

    /**
     * Серверный чекаут-гард. Вызывается из CheckoutController::show() и
     * PaymentController::createPayment() до любого расчёта/списания.
     *
     * Флаг OFF → no-op (поведение байт-в-байт прежнее). Флаг ON → отказ:
     *  - тариф тира со статусом «Скоро» (продажа ещё не открыта);
     *  - подписочный тариф продаваемого тира с неутверждённым сроком;
     *  - цена строки не равна утверждённой сетке.
     *  Легаси-ключи без тира (club_Nm) и архивные тиры не трогаем: их
     *  исторические покупки и продажа должны остаться как были.
     */
    public function guardCheckout(Tariff $tariff): void
    {
        if (! $this->enabled() || $tariff->membership_months === null) {
            return;
        }

        $tier = $tariff->membership_tier;

        if (! $tier instanceof MembershipTier || ! $this->isSoldTier($tier)) {
            return;
        }

        if ($this->isComingSoon($tier)) {
            abort(409, 'Тариф «'.$this->label($tier).'» ещё не продаётся — скоро.');
        }

        if (! $this->salesEnabled()) {
            abort(409, 'Продажа планов приостановлена; оплаченные права сохраняются.');
        }

        $months = (int) $tariff->membership_months;
        $approved = $this->priceFor($tier, $months);

        if ($approved === null) {
            abort(409, 'Этот срок тарифа не входит в утверждённое предложение.');
        }

        if (abs((float) $tariff->price - (float) $approved) > 0.009) {
            abort(409, 'Цена тарифа расходится с утверждённой сеткой — оплата остановлена.');
        }
    }

    /** «64 открытых вводных урока» из утверждённого текста — для сверки витрины. */
    public function promisedIntroLessons(): int
    {
        return (int) config('membership.offer_2026_12.free.intro_lessons', 64);
    }

    /**
     * Три карточки витрины: подпись, тир, сроки с ценами и тарифом для CTA.
     *
     * @param  array<int, Tariff>  $tariffsByMonths
     * @return array<int, array{tier: string, label: string, coming_soon: bool, terms: array<int, array{months: int, price: int, tariff: ?Tariff}>}>
     */
    public function cards(array $tariffsByMonthsByTier): array
    {
        $cards = [];

        foreach (self::SOLD_TIERS as $code) {
            $tier = MembershipTier::from($code);
            $comingSoon = $this->isComingSoon($tier);
            $terms = [];

            foreach (self::TERMS as $months) {
                $price = $this->priceFor($tier, $months);

                if ($price === null) {
                    continue;
                }

                $terms[] = [
                    'months' => $months,
                    'price' => $price,
                    // «Скоро» — чекаут-ссылки нет ни на одном сроке.
                    'tariff' => $comingSoon ? null : ($tariffsByMonthsByTier[$code][$months] ?? null),
                ];
            }

            $cards[] = [
                'tier' => $code,
                'label' => $this->label($tier),
                'coming_soon' => $comingSoon,
                'terms' => $terms,
            ];
        }

        return $cards;
    }
}
