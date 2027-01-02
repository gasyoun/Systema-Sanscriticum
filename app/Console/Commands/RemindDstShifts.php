<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mail\DstShiftAlertMail;
use App\Models\Schedule;
use App\Models\TzAlertSent;
use App\Models\User;
use App\Services\DstShiftAdvisor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * H4434 — DST-будильник (MG 09-09-2026).
 *
 * Утром проверяем учеников с указанной зоной; вечером — только нужные зоны.
 * Находим следующий перевод часов (правила IANA его зоны), первое занятие
 * после перехода и рассылаем 3 напоминания:
 *   - за 7 дней (в 10:00 МСК);
 *   - за день вечером (после 20:00 местного времени);
 *   - за час до занятия — как допстрока в существующем classes:remind-upcoming.
 *
 * Дедуп: tz_alerts_sent (user, transition_date, stage) — уникальный индекс.
 * VPN-фактор (MG): зона только manual/device/admin источники — IP-гео не участвует.
 */
class RemindDstShifts extends Command
{
    protected $signature = 'tz:remind-dst-shifts {--scheduled : Сохранить утренний скан и проверить только нужные вечерние зоны}';

    protected $description = 'Предупреждает нон-МСК учеников о переводе часов, задевающем их занятия (T−7д, T−1д вечером, T−1ч).';

    public function handle(): int
    {
        if (! config('features.dst_shift_alerts', false)) {
            $this->info('Предупреждения о переводе часов отключены.');

            return self::SUCCESS;
        }

        $now = Carbon::now('UTC');
        $eveningZones = $this->option('scheduled') && $now->copy()->timezone('Europe/Moscow')->hour !== 10
            ? $this->eveningZones($now)
            : null;
        if ($eveningZones === []) {
            return self::SUCCESS;
        }

        User::query()
            ->where(function ($q) use ($eveningZones) {
                if ($eveningZones === null) {
                    $q->whereNotNull('timezone')->orWhereNotNull('tz_override');
                } else {
                    $q->whereIn('timezone', $eveningZones)->orWhereIn('tz_override', $eveningZones);
                }
            })
            ->chunkById(200, function ($chunk) use ($now, $eveningZones): void {
                foreach ($chunk as $user) {
                    $this->processUser($user, $now, $eveningZones);
                }
            });

        $this->info('DST-скан завершен.');

        return self::SUCCESS;
    }

    /** Зоны группируются по первому целому UTC-часу в местном окне 20:00–24:00. */
    private function eveningZones(Carbon $now): array
    {
        $day = $now->copy()->startOfDay();
        $byHour = Cache::remember('dst-alert:evening-zones:'.$day->toDateString(), $day->copy()->addDay(), static function () use ($day): array {
            $hours = [];
            foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $tz) {
                $transition = DstShiftAdvisor::nextTransition($tz, $day);
                if ($transition === null) {
                    continue;
                }

                $tick = $transition['date']->copy()->subDay()->setTime(20, 0)->utc();
                if ($tick->minute !== 0) {
                    $tick->addHour()->startOfHour();
                }
                if ($tick->isSameDay($day)) {
                    $hours[$tick->hour][] = $tz;
                }
            }

            return $hours;
        });

        return $byHour[$now->hour] ?? [];
    }

    private function processUser(User $user, Carbon $now, ?array $eveningZones): void
    {
        $tz = $user->effectiveTimezone();

        if ($tz === null || $tz === 'Europe/Moscow' || ($eveningZones !== null && ! in_array($tz, $eveningZones, true))) {
            return;
        }

        $transition = DstShiftAdvisor::nextTransition($tz, $now);

        if ($transition === null) {
            return;
        }

        $session = DstShiftAdvisor::firstSessionAfter($user, $transition['instant']);

        if (! $session instanceof Schedule) {
            return; // Переход не задевает занятий — молчим.
        }

        $shift = DstShiftAdvisor::localShiftFor($user, $session);

        if ($shift === null) {
            return; // Локальное время занятия не изменилось (переход в стороне).
        }

        $transitionDate = $transition['date']->toDateString();
        $title = e(filled($session->title) ? $session->title : 'занятие');

        // --- Stage 1: T−7 дней ---
        if ($eveningZones === null && $now->gte($transition['date']->copy()->subDays(7)->timezone($tz)->startOfDay())
            && $now->lt($transition['date']->copy()->subDay())) {
            $this->sendOnce($user, $transitionDate, 'd7', function () use ($shift, $transition, $tz, $title): string {
                return sprintf(
                    "⏰ <b>Перевод часов в вашей стране</b>\n\n".
                    "Намасте! %s в вашей зоне (%s) переводят часы.\n".
                    "Занятие «%s» остается в то же московское время (%s МСК), но в вашем времени теперь будет <b>%s</b> вместо %s.\n\n".
                    'Проверьте будильник, чтобы не опоздать.',
                    $transition['date']->timezone($tz)->translatedFormat('d F'),
                    $tz,
                    $title,
                    $shift['mskBefore'],
                    $shift['after'],
                    $shift['before'],
                );
            });
        }

        // --- Stage 2: T−1 день, вечером по ЛОКАЛЬНОМУ времени юзера (20:00 его часов) ---
        $eveningLocal = $transition['date']->copy()->subDay()->setTime(20, 0);
        if ($now->gte($eveningLocal) && $now->lt($transition['date'])) {
            $this->sendOnce($user, $transitionDate, 'd1_evening', function () use ($shift, $tz, $title): string {
                return sprintf(
                    "⏰ <b>Завтра перевод часов</b>\n\n".
                    "Намасте! С завтрашнего дня занятие «%s» в вашем времени (%s) начнется в <b>%s</b> вместо %s. Московское время занятия не меняется.\n\n".
                    'Не забудьте про сдвиг — иначе можно не попасть на занятие (группа собирается, кворум важен).',
                    $title,
                    $tz,
                    $shift['after'],
                    $shift['before'],
                );
            });
        }

        // --- Stage 3: T−1 час — вшивается в 60-минутное напоминание (RemindUpcomingClasses).
        // Тут только маркер в БД для дедупа; текст допстроки шлет classes:remind-upcoming
        // через User::isNonMskTimezone() (см. buildText там же). Отдельного пинга нет.
        if ($eveningZones === null && $now->gte($session->start->copy()->subHour()) && $now->lt($session->start)) {
            TzAlertSent::firstOrCreate([
                'user_id' => $user->id,
                'transition_date' => $transitionDate,
                'stage' => 'd1_hour',
            ]);
        }
    }

    private function sendOnce(User $user, string $transitionDate, string $stage, \Closure $text): void
    {
        $exists = TzAlertSent::query()
            ->where('user_id', $user->id)
            ->where('transition_date', $transitionDate)
            ->where('stage', $stage)
            ->exists();

        if ($exists) {
            return;
        }

        $message = $text();

        // TG — главный канал (есть у ~32 активных); email — резерв (реальный у 99%).
        $sent = false;
        if ($user->telegram_id) {
            $sent = (bool) $user->sendTelegramMessage($message);
        }
        if (! $sent && $user->email) {
            $plain = htmlspecialchars_decode(strip_tags($message), ENT_QUOTES);
            \Mail::to($user->email)->send(new DstShiftAlertMail($user, $plain));
            $sent = true;
        }

        if (! $sent) {
            return;
        }

        TzAlertSent::create([
            'user_id' => $user->id,
            'transition_date' => $transitionDate,
            'stage' => $stage,
        ]);
    }
}
