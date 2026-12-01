<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Carbon\CarbonInterface;

/**
 * Единый текст подтверждения отмены (MG 08-09):
 *
 *   ❗ Занятие отменено (отсутствие кворума)
 *
 *   «Рецитация сутр Патанджали, вт 15:00» не состоится.
 *   Следующее занятие: 15.09.2026 в 15:00 (МСК) — 13-е из 16.
 *   Последнее, 16-е занятие пройдет 06.10.2026.
 *
 * Причина — ровно одна главная; «N-е из M» — только когда номер известен;
 * строка о последнем занятии — когда M известен и последнее занятие ещё
 * не прошло (иначе нечего обещать). Датированный вариант (H4253) вместо
 * титула перечисляет отменённые даты; сдвигающий вариант (MG 01-12-2026)
 * говорит, что слоты освобождены и цепочка уехала на N недель.
 */
final class CancelNoticeRenderer
{
    public static function build(
        string $label,
        ?CarbonInterface $nextStart,
        ?int $number,
        ?int $total,
        ?CarbonInterface $lastStart,
        ?string $reason,
        bool $seriesEnded = false,
    ): string {
        $reason = CancelReasonResolver::sanitize($reason);

        $text = '❗ <b>Занятие отменено'.self::reasonSuffix($reason)."</b>\n\n";
        $text .= '«'.htmlspecialchars($label, ENT_QUOTES, 'UTF-8')."» не состоится.\n";
        $text .= self::nextLines($nextStart, $number, $total, $lastStart, $seriesEnded);

        return rtrim($text);
    }

    /**
     * @param  array<int, string>  $cancelled
     * @param  array<int, string>  $missing
     */
    public static function buildDated(
        array $cancelled,
        array $missing,
        ?CarbonInterface $nextStart,
        ?int $number,
        ?int $total,
        ?CarbonInterface $lastStart,
        ?string $reason,
        bool $seriesEnded = false,
    ): string {
        $reason = CancelReasonResolver::sanitize($reason);

        $text = '❗ <b>Занятия отменены'.self::reasonSuffix($reason).'</b>'.(isset($cancelled[0]) ? ': '.implode(', ', $cancelled).'.' : '.')."\n";
        if (isset($missing[0])) {
            $text .= 'На эти даты занятий не нашлось: '.implode(', ', $missing).".\n";
        }
        $text .= self::nextLines($nextStart, $number, $total, $lastStart, $seriesEnded);

        return rtrim($text);
    }

    private static function reasonSuffix(?string $reason): string
    {
        return $reason !== null ? ' ('.htmlspecialchars($reason, ENT_QUOTES, 'UTF-8').')' : '';
    }

    /**
     * Сдвиг цепочки (MG 01-12-2026): датированная отмена больше не убирает
     * строку, а уезжает вместе со всей цепочкой. Текст говорит именно это —
     * «слоты освобождены, занятия уехали», иначе студенты читают отмену,
     * которой с точки зрения расписания не было.
     *
     * @param  array<int, string>  $shifted
     * @param  array<int, string>  $missing
     */
    public static function buildDatedShifted(
        array $shifted,
        array $missing,
        int $weeks,
        ?CarbonInterface $nextStart,
        ?int $number,
        ?int $total,
        ?CarbonInterface $lastStart,
        ?string $reason,
        bool $seriesEnded = false,
    ): string {
        $reason = CancelReasonResolver::sanitize($reason);
        $weeks = max(1, $weeks);

        $text = '❗ <b>Цепочка сдвинута на '.self::weeksLabel($weeks).'</b>'.self::reasonSuffix($reason)."\n\n";
        if (isset($shifted[0])) {
            $text .= 'Слоты '.implode(', ', $shifted).' освобождены; все следующие занятия уехали на '
                .self::weeksLabel($weeks)." вперёд.\n";
        }
        if (isset($missing[0])) {
            $text .= 'На эти даты занятий не нашлось: '.implode(', ', $missing).".\n";
        }
        $text .= self::nextLines($nextStart, $number, $total, $lastStart, $seriesEnded);

        return rtrim($text);
    }

    /** «1 неделю» / «2 недели» / «5 недель». */
    private static function weeksLabel(int $weeks): string
    {
        $mod10 = $weeks % 10;
        $mod100 = $weeks % 100;

        if ($mod10 === 1 && $mod100 !== 11) {
            return $weeks.' неделю';
        }

        if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            return $weeks.' недели';
        }

        return $weeks.' недель';
    }

    private static function nextLines(
        ?CarbonInterface $nextStart,
        ?int $number,
        ?int $total,
        ?CarbonInterface $lastStart,
        bool $seriesEnded,
    ): string {
        $text = '';
        if ($nextStart !== null) {
            $text .= 'Следующее занятие: <b>'.$nextStart->format('d.m.Y').' в '.$nextStart->format('H:i').'</b> (МСК)';
            $text .= self::ordinalSuffix($number, $total);
            $text .= ".\n";
        } elseif ($seriesEnded) {
            $text .= "Запланированных занятий в этом потоке больше нет.\n";
        }

        if ($total !== null
            && $lastStart !== null
            && $lastStart->isFuture()
            && ($nextStart === null || ! $lastStart->equalTo($nextStart))
            && ($number === null || $total === null || $number !== $total)) {
            $text .= 'Последнее, '.$total.'-е занятие пройдет <b>'.$lastStart->format('d.m.Y').'</b>.';
        }

        return $text;
    }

    /** Хвост строки «Следующее занятие…»: « — 13-е из 16» / « — 16-е из 16, последнее» / « — 13-е» / «». */
    public static function ordinalSuffix(?int $number, ?int $total): string
    {
        if ($number === null) {
            return '';
        }

        if ($total === null) {
            return ' — '.$number.'-е';
        }

        return $number === $total
            ? ' — '.$number.'-е из '.$total.', последнее'
            : ' — '.$number.'-е из '.$total;
    }
}
