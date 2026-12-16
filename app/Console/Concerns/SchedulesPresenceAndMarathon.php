<?php

namespace App\Console\Concerns;

use App\Jobs\CloseStaleSessionsJob;
use App\Jobs\PruneStaleVisitorPresencesJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

trait SchedulesPresenceAndMarathon
{
    /** activity jobs, avatar sync, absent notices, Zoom sync, lead magnets. */
    private function schedulePresenceAndSync(Schedule $schedule): void
    {
        // --- ТРЕКИНГ АКТИВНОСТИ ---
        // Закрываем сессии, у которых нет heartbeat > 15 минут
        $schedule->job(new CloseStaleSessionsJob)
            ->everyFiveMinutes()
            ->withoutOverlapping(10)         // защита от двойного запуска (если прошлый ещё не завершился)
            ->onOneServer()                  // если когда-то будет несколько серверов — запускать на одном
            ->name('close-stale-sessions');  // имя для логов и блокировки

        // Вымести устаревшие строки присутствия посетителей (H1197, Jivo-паритет
        // Pillar 2): старше support_presence.prune_after_minutes. Эфемерная таблица —
        // персональные данные анонимного посетителя не залёживаются (152-ФЗ). Гейта
        // по флагу тут нет: при выключенном presence таблица пуста → джоба — no-op.
        $schedule->job(new PruneStaleVisitorPresencesJob)
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('prune-stale-visitor-presences');

        // 152-ФЗ ст. 5 ч. 7: обнулить IP старше config('privacy.ip_retention_days')
        // в журналах активности. No-op, пока features.privacy_prune выключен.
        $schedule->command('privacy:prune --scheduled')
            ->dailyAt('04:50')
            ->withoutOverlapping(30)
            ->onOneServer()
            ->name('privacy-prune');

        // --- ОБНОВЛЕНИЕ АВАТАРОК TG/VK ---
        // Раз в неделю освежаем аватарки тех, кого не синхронизировали 7+ дней
        // (или ни разу). Троттлинг внутри команды (--sleep) против rate-limit.
        $schedule->command('avatars:sync --apply --stale-days=7 --limit=300 --sleep=120')
            ->weeklyOn(2, '04:30') // вторник 04:30 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('sync-avatars');

        // --- УВЕДОМЛЕНИЕ ПРОПУСТИВШИМ ЗАНЯТИЕ (опт-ин) ---
        // Гейт и задержка — внутри команды (MarketingSetting), дедуп по
        // absent_notified_at. Окно проверяется часто, шлёт через N мин после конца.
        $schedule->command('classes:notify-absent')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('notify-absent-students');

        // --- СВЕРКА ПОСЕЩАЕМОСТИ ZOOM (страховка вебхука) ---
        // Ночью догружаем участников прошедших занятий через Reports API — на
        // случай пропущенных participant-вебхуков. Реалтайм покрывает вебхук.
        $schedule->command('zoom:sync-attendance --days=2')
            ->dailyAt('04:15')
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('sync-zoom-attendance');

        // H3247: пробные Deal после Zoom-сверки. Гейт внутри команды.
        $schedule->command('crm:reconcile-trial-attendance')
            ->dailyAt('04:18')
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('reconcile-trial-attendance');

        // --- АВТОСБОР ПОСЕЩАЕМОСТИ ПОСЛЕ ЗАВЕРШИВШЕГОСЯ ДНЯ ЗАНЯТИЙ (H8494) ---
        // Существующая W3-машина (attendance:backfill-streams: только вставки,
        // идемпотентный ключ schedule_id+participant_uuid, слепой период
        // называется вслух) вместо ручных диагностических прогонов. --scheduled
        // задаёт окно «вчера..сегодня»: занятие, закончившееся после 23:40,
        // добирается следующим прогоном — повторное покрытие окна дублей не
        // даёт. Вердикт-строка found/skipped уходит в лог и TG админам.
        // zoom:backfill-attendance (H3085) сюда сознательно НЕ входит: его
        // --apply заводит занятия задним числом, а атрибуция запуска общей
        // комнаты курсу — решение человека (H3761); вердикт громко называет
        // занятия без meeting_id, чтобы прогон H3085 оставался точечным и
        // ручным. Реалтайм по-прежнему покрывает вебхук, 04:15 — pull-сверка.
        $schedule->command('attendance:backfill-streams --scheduled --apply')
            ->dailyAt('23:40')
            ->withoutOverlapping(30)
            ->onOneServer()
            ->name('auto-capture-attendance');

        // --- ЕЖЕНЕДЕЛЬНАЯ СВЕРКА «РАСПИСАНИЕ ↔ ZOOM» (H8495, read-only гард) ---
        // Воскресенье 06:00 — ДО напоминаний наступающей недели (remind-upcoming
        // шлёт за ~60 минут до каждого занятия). Живой GET /meetings/{id} по
        // разрешённым id занятий ближайших 7 дней (одна recurring-встреча на
        // курс, H1642 GC-B1 — GET один на уникальный id) и вердикт
        // missing/dead/mismatch админам в TG до фантомных «Скоро занятие»
        // (класс 04-09-2026, продлёнка). ТОЛЬКО чтение: недостающая встреча
        // создаётся человеком в админке — авто-создания нет.
        $schedule->command('zoom:verify-schedule --notify')
            ->weeklyOn(0, '06:00')
            ->withoutOverlapping(30)
            ->onOneServer()
            ->name('verify-schedule-zoom');

        // --- ЛИД-МАГНИТ ЗА N МИНУТ ДО ВЕБИНАРА ---
        // Окно проверяется внутри команды (isMagnetWindowOpen у лендинга).
        $schedule->command('magnets:deliver-due')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('deliver-due-lead-magnets');

    }

    /** marathon content/recording/warm-tail/channel posts + webinar recordings and invites. */
    private function scheduleMarathon(Schedule $schedule): void
    {
        // --- МАРАФОН: DAY 1/2/3 КОНТЕНТ ПО ЛИЧНОМУ ДНЮ (H440/H464/H487) ---
        // currentDay() считается от day0_started_at энрола, НЕ от общего календаря.
        $schedule->command('marathon:deliver-due')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('deliver-due-marathon-content');

        // --- МАРАФОН: ЗАПИСЬ ЖИВОЙ КОНСУЛЬТАЦИИ ДНЯ 3 (H487) ---
        // Триггер — MG проставил Schedule.zoom_recording_url; не таймер от start.
        $schedule->command('marathon:deliver-recording')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('deliver-marathon-recording');

        // --- МАРАФОН: ТЁПЛЫЙ ХВОСТ ДНИ 4-16 (H440 Phase 6) ---
        // Только неоплатившие (paid_at null); идемпотентность — warm_tail_last_day_sent.
        $schedule->command('marathon:deliver-warm-tail')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('deliver-marathon-warm-tail');

        // --- МАРАФОН: ПОСТЫ В КАНАЛ @samskrte (H1067/H1936) ---
        // Требует: magnet-бот администратор канала с правом Post Messages (Telegram-side,
        // делается вручную в приложении). Идемпотентность — marathon_channel_posts_sent.
        $schedule->command('marathon:publish-channel-posts --post=1 --live')
            ->cron('0 10 14 8 *')->timezone('Europe/Moscow')
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('marathon-channel-post-1-announce');

        // G31 / H3204 — start-post cron + when() both read marathon.launch_date
        // so a later 28 August cannot re-publish the cohort-zero «день старта».
        $launchDate = (string) config('marathon.launch_date', '2026-08-28');
        $launch = Carbon::parse($launchDate, 'Europe/Moscow');
        $schedule->command('marathon:publish-channel-posts --post=2 --live')
            ->cron(sprintf('0 10 %d %d *', $launch->day, $launch->month))
            ->timezone('Europe/Moscow')
            ->when(fn () => now('Europe/Moscow')->toDateString() === $launchDate)
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('marathon-channel-post-2-start');

        // Evergreen, weekly, starting after the cohort is live (~1 week post-start).
        $schedule->command('marathon:publish-channel-posts --post=3 --live')
            ->weeklyOn(1, '10:00')->timezone('Europe/Moscow')
            ->when(fn () => now('Europe/Moscow')->greaterThanOrEqualTo(
                Carbon::parse('2026-09-04', 'Europe/Moscow')
            ))
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('marathon-channel-post-3-evergreen');

        // --- ПИСЬМО ЛИДАМ СО ССЫЛКОЙ НА ЗАПИСЬ ВЕБИНАРА ---
        // Триггер — админ заполнил webinar_recording_url; команда сама отсечёт уже отправленных.
        $schedule->command('webinar:deliver-recordings')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('deliver-webinar-recordings');

        // --- ПИСЬМО-ПРИГЛАШЕНИЕ НА ВЕБИНАР СО ССЫЛКОЙ НА ЭФИР ---
        // Раньше триггером служил шаг бота в n8n (/api/webhooks/lead-step).
        // Теперь команда сама находит лидов предстоящих вебинаров без
        // отправленного приглашения; уже отправленных отсекает LeadStepEmail.
        $schedule->command('webinar:send-invites')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('send-webinar-invites');

    }

    /** scheduled announcement dispatcher. */
    private function scheduleAnnouncements(Schedule $schedule): void
    {
        // Планировщик анонсов (H816 PR 2): рассылает запланированные анонсы,
        // у которых наступил scheduled_at. Дедуп по dispatched_at внутри
        // диспетчера — no-op, если запланированных «на сейчас» анонсов нет.
        $schedule->command('announcements:dispatch-due')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('dispatch-due-announcements');

    }
}
