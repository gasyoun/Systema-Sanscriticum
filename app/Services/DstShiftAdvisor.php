<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * H4434 — DST-движок (MG 09-09-2026).
 *
 * Смысл алертов — не «в стране перевели часы», а «локальное время ВАШЕГО
 * следующего занятия изменилось»: у Дели/Ростова переходов нет — алертов нет;
 * калифорнийский сдвиг «суббота → пятница» ловится тем же механизмом, потому
 * что правила берутся из IANA-зоны самого юзера, не из хардкода.
 *
 * Каденция привязана к занятию: T−7 дней, T−1 день вечером (по локальным
 * часам юзера), T−1 час (строка вшивается в существующее 60-минутное
 * напоминание занятий — отдельного пинга нет).
 */
class DstShiftAdvisor
{
    /** Сколько дней вперёд искать переходы. */
    private const HORIZON_DAYS = 40;

    /**
     * Следующий перевод часов в зоне юзера после $from (UTC-момент).
     *
     * @return array{instant: Carbon, date: Carbon, beforeOffset: int, afterOffset: int}|null
     */
    public static function nextTransition(string $tz, Carbon $from): ?array
    {
        try {
            $zone = new \DateTimeZone($tz);
        } catch (\Exception) {
            return null;
        }

        if ($tz === 'Europe/Moscow' || $zone->getOffset($from->toDateTimeImmutable()) === $zone->getOffset($from->copy()->addDays(self::HORIZON_DAYS)->toDateTimeImmutable())) {
            // Быстрый выход: зона без DST или переход не в горизонте.
            // getTransitions всё равно нужен для точной даты — идём дальше,
            // если зона вообще имеет переходы.
        }

        $transitions = $zone->getTransitions(
            $from->copy()->subDay()->getTimestamp(),
            $from->copy()->addDays(self::HORIZON_DAYS)->getTimestamp(),
        );

        if ($transitions === false || count($transitions) < 2) {
            return null;
        }

        // Первый переход строго после $from (index 0 — текущее состояние).
        foreach ($transitions as $i => $tr) {
            $ts = Carbon::createFromTimestamp($tr['ts'], 'UTC');
            if ($ts->lte($from)) {
                continue;
            }

            return [
                'instant' => $ts,
                'date' => $ts->copy()->timezone($tz)->startOfDay(),
                'beforeOffset' => $transitions[$i - 1]['offset'] ?? $transitions[0]['offset'],
                'afterOffset' => $tr['offset'],
            ];
        }

        return null;
    }

    /**
     * Первое занятие с момента перехода. Как в ClassRoster, группа приоритетнее курса.
     */
    public static function firstSessionAfter(User $user, Carbon $transitionStartUtc): ?Schedule
    {
        $groupIds = $user->activeGroups()->pluck('groups.id');
        if ($groupIds->isEmpty()) {
            return null;
        }

        return Schedule::query()
            ->where(function ($q) use ($groupIds) {
                $q->whereIn('group_id', $groupIds)
                    ->orWhere(function ($courseWide) use ($groupIds) {
                        $courseWide->whereNull('group_id')
                            ->whereHas('course.groups', fn ($groups) => $groups->whereIn('groups.id', $groupIds));
                    });
            })
            ->where('start', '>=', $transitionStartUtc->copy()->timezone('Europe/Moscow'))
            ->orderBy('start')
            ->first();
    }

    /**
     * Текст локального сдвига: «занятие 14 марта (суббота) в вашем времени
     * сместится с 14:00 на 13:00» — или null, если локальное время не изменилось.
     *
     * @return array{before: string, after: string, mskBefore: string, mskAfter: string}|null
     */
    public static function localShiftFor(User $user, Schedule $session): ?array
    {
        $tz = $user->effectiveTimezone();

        if ($tz === null || $tz === 'Europe/Moscow') {
            return null;
        }

        try {
            $zone = new \DateTimeZone($tz);
        } catch (\Exception) {
            return null;
        }

        $startUtc = $session->start->copy()->timezone('UTC');

        // Сравниваем одно и то же занятие при смещениях до и после перехода.
        $transitions = $zone->getTransitions(
            $startUtc->copy()->subDays(10)->getTimestamp(),
            $startUtc->getTimestamp() + 1, // Включаем сам момент перехода, точную границу проверяем ниже.
        );

        if ($transitions === false || count($transitions) < 2) {
            return null;
        }

        $beforeOffset = $transitions[0]['offset'];
        foreach ($transitions as $transition) {
            $afterOffset = $transition['offset'];
            if ($transition['ts'] > $startUtc->getTimestamp() || $afterOffset === $beforeOffset) {
                continue;
            }

            // Повторная конвертация через зону на границе могла бы применить DST дважды.
            $msk = $startUtc->copy()->timezone('Europe/Moscow')->format('H:i');

            return [
                'before' => $startUtc->copy()->addSeconds($beforeOffset)->format('H:i'),
                'after' => $startUtc->copy()->addSeconds($afterOffset)->format('H:i'),
                'mskBefore' => $msk,
                'mskAfter' => $msk,
            ];
        }

        return null;
    }
}
