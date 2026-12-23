<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MembershipTier;
use App\Models\Course;
use App\Models\Tariff;
use App\Services\Membership\LadderV2;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Страница апгрейда (ADR-0018 п.7).
 *
 * Зачем отдельная страница, а не 403. С 01-12-2026 библиотека и стандартные
 * упражнения входят в «Оптимальный»; человек, который их открывал вчера,
 * получает не «доступ закрыт», а объяснение, что именно изменилось, сколько
 * стоит и где купить. Голый 403 в первый день запуска читается как поломка,
 * а не как тариф.
 *
 * Цены берутся по тому же правилу H2645, что и на витрине: строка БД (месячный
 * тариф курса `club`), fallback на config — только если строки нет вовсе.
 */
final class MembershipUpgradeController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless((bool) config('features.club_membership'), 404);

        $course = Course::query()
            ->where('slug', (string) config('membership.club.course_slug', 'club'))
            ->first();

        $monthly = function (MembershipTier $tier) use ($course): ?Tariff {
            if (! $course instanceof Course) {
                return null;
            }

            return $course->tariffs()
                ->where('membership_months', 1)
                ->where('membership_tier', $tier->value)
                ->first();
        };

        $basicTariff = $monthly(MembershipTier::Basic);
        $clubTariff = $monthly(MembershipTier::Club);
        $ladder = app(LadderV2::class);
        $offer = app(ThreeTierOffer::class);

        $ladderLabels = collect(MembershipTier::cases())
            ->mapWithKeys(fn (MembershipTier $tier) => [$tier->value => $ladder->labelFor($tier)])
            ->all();

        return view('shop.upgrade', [
            'from' => (string) $request->query('from', ''),
            'ladderV2' => $ladder->active(),
            // H8790: при включённом трёхплановом предложении «Клуб» назван
            // «Шикша» и здесь; при выключенном массив прежний байт-в-байт.
            'labels' => $offer->labelsOver($ladderLabels),
            'threeTier' => $offer->enabled(),
            'clubSalesEnabled' => ! $offer->enabled() || $offer->salesEnabled(),
            'basicTariff' => $basicTariff,
            'clubTariff' => $clubTariff,
            'basicPrice' => $basicTariff?->price ?? MembershipTier::Basic->monthlyPrice(),
            'clubPrice' => $clubTariff?->price ?? MembershipTier::Club->monthlyPrice(),
        ]);
    }
}
