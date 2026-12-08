<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Tariff;
use App\Services\Membership\ClubMembershipService;
use App\Services\Membership\LadderV2;
use App\Services\Membership\ThreeTierOffer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Самостоятельный отказ от продления клуба и возврат продления (H2644),
 * плюс публичный лендинг + прайсинг клуба (H2645).
 *
 * Что здесь НЕ происходит и почему. Отказ НЕ снимает доступ: продление ручное,
 * оплаченный период уже оплачен, и отбирать его за «не продлевать» — это отъём
 * купленного. Гасится ровно намерение продлевать; право доживает до ends_at и
 * снимается демоном `membership:expire-club` на общих основаниях.
 *
 * Формулировка на странице ограничена §2.4 спецификации: 1 703 из 1 705 уроков —
 * unlisted-ссылки YouTube, и открытая студентом ссылка продолжает работать после
 * конца подписки. Поэтому текст говорит, что заканчивается ПРАВО, а не доступ.
 * Обещать отзыв того, что механизм доставки отозвать не может, — это ровно та
 * форма заявления, из которой вырастает спор о возврате денег.
 */
final class MembershipController extends Controller
{
    public function __construct(private readonly ClubMembershipService $service) {}

    /**
     * Публичный лендинг подписки на личный кабинет (ADR-0018).
     *
     * Контракт страницы — месячная лестница кабинета (Базовый / Оптимальный /
     * Максимальный / Премиум «позже») с ИИ-функциями в тарифах. С 01-12-2026
     * страница публична: гейт isSuperAdmin снят, потому что лестница включилась
     * по дате и без витрины пейволл резал бы людей, которым негде заплатить.
     * Единственный гейт — features.club_membership (404 до включения контура).
     *
     * Правило цен H2645 сохранено: число на карточке — это строка БД
     * (месячный тариф курса `club`); fallback на membership.tiers.*.monthly_price
     * допустим только когда строки нет вовсе (страница не должна 404-ить).
     * Чекаут-ссылка — только у активного тарифа; Top сознательно без ссылки:
     * он не продаётся до отдельного go/no-go (config/features.php).
     */
    public function landing(Request $request): View
    {
        abort_unless((bool) config('features.club_membership'), 404);

        $course = Course::query()
            ->where('slug', (string) config('membership.club.course_slug'))
            ->first();
        abort_if($course === null, 404);

        $monthlyTariff = fn (MembershipTier $tier): ?Tariff => $course->tariffs()
            ->where('membership_months', 1)
            ->where('membership_tier', $tier->value)
            ->first();

        $tierTariffs = fn (MembershipTier $tier) => $course->tariffs()
            ->where('is_active', true)
            ->whereIn('membership_months', [1, 3, 12])
            ->where('membership_tier', $tier->value)
            ->orderBy('membership_months')
            ->get()
            ->keyBy('membership_months');

        $basicTariffs = $tierTariffs(MembershipTier::Basic);
        $clubTariffs = $tierTariffs(MembershipTier::Club);
        $topTariffs = $tierTariffs(MembershipTier::Top);
        $basicTariff = $basicTariffs->get(1) ?? $monthlyTariff(MembershipTier::Basic);
        $clubTariff = $clubTariffs->get(1) ?? $monthlyTariff(MembershipTier::Club);
        $topTariff = $monthlyTariff(MembershipTier::Top);

        // H8790: утверждённое трёхплановое предложение (Чандала/Шикша/Арий).
        // Флаг OFF → прежняя 4-карточная страница байт-в-байт.
        if ((bool) config('features.membership_three_tier_offer', false)) {
            $offer = app(ThreeTierOffer::class);

            return view('shop.club-three-tier', [
                'cards' => $offer->cards([
                    'club' => $clubTariffs->all(),
                    'top' => $topTariffs->all(),
                ]),
                'freeLessonsCount' => Lesson::query()->shownOnMain()->count(),
                'promisedIntroLessons' => $offer->promisedIntroLessons(),
                'salesEnabled' => $offer->salesEnabled(),
            ]);
        }

        return view('shop.club', [
            'basicTariff' => $basicTariff,
            'clubTariff' => $clubTariff,
            'topTariff' => $topTariff,
            'basicTariffs' => $basicTariffs,
            'clubTariffs' => $clubTariffs,
            'basicPrice' => $basicTariff?->price ?? MembershipTier::Basic->monthlyPrice(),
            'clubPrice' => $clubTariff?->price ?? MembershipTier::Club->monthlyPrice(),
            'topPrice' => $topTariff?->price ?? MembershipTier::Top->monthlyPrice(),
            'ladderV2' => app(LadderV2::class)->active(),
            'labels' => collect(MembershipTier::cases())->mapWithKeys(
                fn (MembershipTier $tier) => [$tier->value => app(LadderV2::class)->labelFor($tier)]
            )->all(),
            'freeLessonsCount' => Lesson::query()->shownOnMain()->count(),
            // Та же цифра, что списывает «Спроси Сократа» (LessonAiService::trialTotal).
            'trialAiRequests' => (int) config('lesson_ai.trial_requests', 3),
        ]);
    }

    public function cancel(): RedirectResponse
    {
        abort_unless((bool) config('features.membership_cancellation'), 404);

        $membership = $this->service->cancelRenewal(auth()->user());

        if (! $membership instanceof ClubMembership) {
            return back()->with('error', 'Действующей клубной подписки нет.');
        }

        // H8790: при включённом трёхплановом предложении клубный тир назван
        // «Шикша»; при выключенном флаге текст прежний байт-в-байт.
        $clubLabel = (bool) config('features.membership_three_tier_offer', false)
            ? (string) config('membership.offer_2026_12.labels.club', 'Шикша')
            : 'Клуб';

        return back()->with('success', 'Продление отключено. '.$clubLabel.' работает до '
            .$membership->ends_at->translatedFormat('d F Y').'.');
    }

    public function resume(): RedirectResponse
    {
        abort_unless((bool) config('features.membership_cancellation'), 404);

        $membership = $this->service->resumeRenewal(auth()->user());

        if (! $membership instanceof ClubMembership) {
            return back()->with('error', 'Действующей клубной подписки нет.');
        }

        return back()->with('success', 'Продление включено обратно.');
    }
}
