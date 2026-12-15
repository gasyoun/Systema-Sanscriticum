<?php

declare(strict_types=1);

namespace App\Services\Membership;

use App\Enums\MembershipTier;
use App\Models\ClubMembership;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Как кабинет называет подписку и что в неё входит — одно на всех поверхностях:
 * карточка в кабинете, страница «Оплата получена», письма о продлении. Те же
 * имена, что на витрине /klub и на странице апгрейда (LadderV2 + подписи
 * предложения H8790), а не внутренние ключи free/basic/club/top; список
 * «что входит» — строками той витрины, которая включена.
 *
 * Зачем: до 08-12-2026 кабинет называл любой платный уровень «Клуб», письма о
 * продлении — «Клуб» и «Базовый», хотя на витрине с 01-12 это «Максимальный»
 * и «Оптимальный», а «Базовый» там называется бесплатный уровень. Оплативший
 * не мог понять, что именно у него активно.
 */
final class MembershipLabels
{
    /**
     * Архивные продукты «в записи» в лестнице не участвуют — называем как их
     * витрина (resources/views/shop/subscription.blade.php).
     */
    private const ARCHIVE_LABELS = [
        'standard' => 'Стандарт · в записи',
        'professional' => 'Профессионал · в записи',
    ];

    /** Срок покупки словами: месяц / квартал / год. */
    private const TERMS = [1 => 'месяц', 3 => 'квартал', 12 => 'год'];

    /** Название уровня без кавычек: «Максимальный», «Оптимальный». */
    public function forTier(?MembershipTier $tier): string
    {
        if (! $tier instanceof MembershipTier) {
            return '';
        }

        $labels = $this->all();

        return $labels[$tier->value] ?? (self::ARCHIVE_LABELS[$tier->value] ?? $tier->value);
    }

    /** Название уровня в кавычках — для текстов: подписка «Максимальный». */
    public function quoted(?MembershipTier $tier): string
    {
        $label = $this->forTier($tier);

        return $label === '' ? '' : '«'.$label.'»';
    }

    /** Все уровни: лестница, поверх — подписи предложения; как на витрине /klub. */
    public function all(): array
    {
        $ladder = app(LadderV2::class);

        $labels = collect(MembershipTier::cases())
            ->mapWithKeys(fn (MembershipTier $tier): array => [$tier->value => $this->ladderLabel($tier, $ladder)])
            ->all();

        return app(ThreeTierOffer::class)->labelsOver($labels);
    }

    /**
     * Что входит в уровень — строками витрины /klub. Витрины две, и обещают
     * они разное: при включённом предложении H8790 /klub рендерит
     * «Чандала/Шикша/Арий» (у «Ария» нет «по любым курсам», зато есть архив),
     * иначе — месячную лестницу. Карточка повторяет ту, что перед студентом,
     * и не обещает больше неё. Уровни вне предложения предложение не описывает
     * (basic, архивные) — для них остаются строки лестницы.
     *
     * @return list<string>
     */
    public function includesFor(MembershipTier $tier): array
    {
        $offer = app(ThreeTierOffer::class)->enabled()
            ? (array) config("membership.cabinet.offer_includes.{$tier->value}", [])
            : [];

        $lines = $offer !== []
            ? $offer
            : (array) config("membership.cabinet.includes.{$tier->value}", []);

        // H8803: строка может обещать ФУНКЦИЮ под флагом. Пока флаг выключен,
        // строки нет и в карточке — иначе кабинет обещает то, чего на проде
        // нет (09-12-2026: «Ответы ИИ Сократа» при features.lesson_ai = OFF).
        return array_values(array_filter(
            $lines,
            fn (string $line): bool => $this->lineIsAvailable($line),
        ));
    }

    /** Доступна ли строка «что входит»: у обещаний функций есть свой флаг. */
    private function lineIsAvailable(string $line): bool
    {
        $feature = (string) config("membership.cabinet.feature_lines.{$line}", '');

        return $feature === '' || (bool) config("features.{$feature}", false);
    }

    /**
     * Что куплено платежом: уровень и срок читаются из неизменяемого ключа
     * доступа, суммы не классифицируем (как в ClubMembershipService::tierFor()).
     * Период по платежу — если вебхук уже успел его завести.
     *
     * Ключ без уровня и срока (ручной платёж из админки на курсе членства):
     * это подписка, но какой уровень и на сколько — из платежа не следует.
     * Пустые label/term означают «не знаем»: страница не угадывает, а при
     * включённых уровнях сервис такой период и вовсе не заводит.
     *
     * @return array{label: string, term: string, ends_at: ?Carbon}|null null — это не подписка
     */
    public function planForPayment(?Payment $payment): ?array
    {
        // Контур членства выключен — подписки как продукта нет, страница оплаты
        // называет покупку как раньше (название курса).
        if (! (bool) config('features.club_membership') || ! $payment instanceof Payment) {
            return null;
        }

        $service = app(ClubMembershipService::class);
        $tier = $service->tierFor($payment);
        $term = '';

        if ($tier instanceof MembershipTier) {
            $months = $service->termMonthsFor($payment);
            $term = self::TERMS[$months] ?? $months.' мес';
        } elseif (! $service->isClubPayment($payment)) {
            return null;
        }

        $endsAt = ClubMembership::query()->where('payment_id', $payment->id)->value('ends_at');

        return [
            'label' => $this->forTier($tier),
            'term' => $term,
            'ends_at' => $endsAt !== null ? Carbon::parse($endsAt) : null,
        ];
    }

    /**
     * Уровень оплаченного периода — то, что назовёт карточка кабинета.
     *
     * У строки периода уровень есть не всегда: колонки tier_code может не быть
     * целиком (failsafe H2744 — деплой без миграции; 16-08-2026 кабинет
     * падал с 500 ровно на таком чтении) или период заведён до уровней. NULL
     * здесь не «неизвестно», а «уровень, который гейты реально дают этому
     * человеку» — его и спрашиваем у ClubEntitlement, тот умеет жить без
     * колонки (любой живой период = Club).
     */
    public function tierForMembership(ClubMembership $membership, ?User $user = null): ?MembershipTier
    {
        if ($membership->tier_code instanceof MembershipTier) {
            return $membership->tier_code;
        }

        $user ??= $membership->user;

        return app(ClubEntitlement::class)->activeTierFor($user);
    }

    private function ladderLabel(MembershipTier $tier, LadderV2 $ladder): string
    {
        $set = $ladder->active() ? 'labels' : 'legacy_labels';
        $label = config("membership.ladder_v2.{$set}.{$tier->value}");

        return is_string($label) && $label !== '' ? $label : (self::ARCHIVE_LABELS[$tier->value] ?? $tier->value);
    }
}
