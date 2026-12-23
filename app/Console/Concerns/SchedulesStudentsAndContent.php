<?php

namespace App\Console\Concerns;

use App\Models\Season;
use Illuminate\Console\Scheduling\Schedule;

trait SchedulesStudentsAndContent
{
    /** class reminders, DST alerts, group links, onboarding, care, prana. */
    private function scheduleStudentReminders(Schedule $schedule): void
    {
        // Напоминание студентам о скором занятии (за ~60 мин до старта, по Schedule).
        // Окно и дедуп — внутри команды (reminded_at).
        $schedule->command('classes:remind-upcoming')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('remind-upcoming-classes');

        // Карточки открытых занятий в @samskrte_bot (галочка bot_card_enabled):
        // анонс за 2–3 дня, утро в день занятия (ранние — накануне в 19:00),
        // ссылка Zoom нажавшим «Я иду». Флаг и дедуп — внутри команды.
        // Анонс и утро — каждые 5 минут в своём часе, а не в одну минуту:
        // при медленном telegram-support:sync schedule:run пропускает каждую
        // вторую минуту (flock), и рассылка на ровное 09:00 не уходила
        // (22-10-2026). Повтор безопасен — получившие отсеиваются в команде.
        $schedule->command('open-lessons:cards --stage=announce')
            ->cron('*/5 12 * * *')
            ->withoutOverlapping(30)
            ->onOneServer()
            ->name('open-lesson-cards-announce');
        $schedule->command('open-lessons:cards --stage=morning')
            ->cron('*/5 9,19 * * *')
            ->withoutOverlapping(30)
            ->onOneServer()
            ->name('open-lesson-cards-morning');
        $schedule->command('open-lessons:cards --stage=zoom')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('open-lesson-cards-zoom');

        // H4434 — DST-будильник нон-МСК ученикам (T−7д, T−1д вечером, T−1ч).
        // Полный скан — в 10:00 МСК; остальные часы выбирают только местный вечер перед переходом.
        $schedule->command('tz:remind-dst-shifts --scheduled')
            ->hourly()
            ->when(fn (): bool => (bool) config('features.dst_shift_alerts', false))
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('remind-dst-shifts');

        // Авто-постинг ссылки на занятие в Telegram-чат группы (за ~15 мин до
        // старта, ОДНО сообщение на группу — в отличие от remind-upcoming, что
        // шлёт персональные ЛС). Гейт (class_link_autopost_enabled), окно и дедуп
        // (group_link_posted_at) — внутри команды; без telegram_chat_id у группы — no-op.
        $schedule->command('classes:post-group-link')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('post-class-link-to-group');

        // Автоопрос о присутствии в чат группы перед занятием (Буду / Опоздаю /
        // Не смогу). Гейт (features.attendance_poll_autopost), окно и дедуп по
        // слоту (telegram_polls) — внутри команды; флаг OFF → no-op.
        $schedule->command('classes:post-attendance-poll')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('post-attendance-poll-to-group');

        // Закрытие автоопросов о присутствии перед занятием + итоги админам в
        // личку (с кнопкой отмены при недоборе «буду»). Гейт
        // (features.attendance_poll_report_admins) и окно — внутри команды.
        $schedule->command('classes:close-attendance-polls')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('close-attendance-polls');

        // Еженедельная сводка в чат онбординга: % с доступом, кто ни разу не заходил.
        $schedule->command('onboarding:weekly-digest')
            ->weeklyOn(1, '09:30') // понедельник 09:30 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('onboarding-weekly-digest');

        // Еженедельный автонапоминание тем же не заходившим: Telegram → VK → SMS
        // → email (см. SendCabinetInvites). Батч 50/неделю — не спам-флаги, не
        // блокировать очередь; --resend не передаём, каждый получает ровно один
        // повторный призыв, пока не пришёл (cabinet_invite_sent_at дедупит).
        $schedule->command('students:send-login-invites --send --limit=50')
            ->weeklyOn(1, '10:00') // понедельник 10:00 МСК, после дайджеста
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('send-login-invites');

        // H5184 N07 — churn-сигнал «stalled_7d» (30д активность есть, 7д нет):
        // JSON в n8n-вебхук, A/B 50/50 по хешу id, дедуп/состояние внутри
        // команды. Понедельник 09:00 МСК, до дайджеста онбординга (09:30).
        $schedule->command('edtech:churn-signals')
            ->weeklyOn(1, '09:00') // понедельник 09:00 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('edtech-churn-signals');

        // H5022 (MG 16-09-2026): через 48 ч после успешной оплаты без входа в
        // кабинет — ОДНО повторное приглашение (Telegram → email) с magic-ссылкой.
        // Гейт features.reinvite_48h (REINVITE_48H, по умолчанию ON) и дедуп
        // (ActivityEvent reinvite_48h_sent) — внутри команды; окно свежих оплат
        // 30 дней, батч 50/день — старых never-login добирает еженедельная капля выше.
        $schedule->command('students:reinvite-48h --send --limit=50')
            ->dailyAt('11:00') // 11:00 МСК, после понедельничной волны приглашений
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('reinvite-48h-paid-never-login');

        // H4392 (MG 08-09-2026): «Кто на чём закончил» — еженедельный пост в чат
        // «Институт» (TELEGRAM_INSTITUTE_CHAT_ID; флаг WEEKLY_FINISH_REPORT_ENABLED).
        // Понедельник 10:30 МСК, после приглашений; команда сама гейтится флагом,
        // без него — тихий выход.
        $schedule->command('care:weekly-finish')
            ->weeklyOn(1, '10:30') // понедельник 10:30 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('care-weekly-finish');

        // Сгорание (decay) тратимой праны у давно неактивных студентов — еженедельно,
        // в ночное окно. Команда сама пропускает прогон, если decay выключен
        // (config prana.decay.enabled=false, дефолт), так что повесить безопасно:
        // включение делается флагом PRANA_DECAY_ENABLED без правки расписания.
        $schedule->command('prana:decay')
            ->weeklyOn(1, '04:00') // понедельник 04:00 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('prana-decay');

        // H4966: ежедневный монитор протухшего пина пробного занятия
        // (Course.trial_schedule_id в прошлом) — алерт админам в Telegram.
        $schedule->command('trial:check-freshness')
            ->dailyAt('09:00') // 09:00 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('trial-check-freshness');

        // Пробное само переходит на следующее занятие группы, когда текущее
        // началось (features.trial_auto_advance, по умолчанию OFF).
        $schedule->command('trial:auto-advance')
            ->everyFifteenMinutes()
            ->when(fn () => (bool) config('features.trial_auto_advance'))
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('trial-auto-advance');

        // Донабор закрывается сам: enrolling-курс, у которого прошло последнее
        // занятие, уходит в «В записи» (MG 18-10-2026 — не ждать ручного
        // переключения админом). Проверка дешёвая: enrolling-курсов десятки,
        // CourseCadence::forMany() — два запроса на весь прогон. Час, а не
        // сутки, чтобы бейдж не врал «Идет набор» уже на следующий день.
        $schedule->command('courses:close-finished-enrolling')
            ->hourly()
            ->withoutOverlapping(30)
            ->onOneServer()
            ->name('close-finished-enrolling');
    }

    /** Season 1 open/notify/close cron + leaderboard refresh. */
    private function scheduleSeasonOne(Schedule $schedule): void
    {
        // Сезон 1: старт 01.09.2026 00:00 MSK (UTC+3 → UTC 21:00 31.08)
        $schedule->command('season:open 1')
            ->cron('0 21 31 8 *')
            ->onOneServer()
            ->name('season-1-open');

        // Сезон 1: уведомление студентам о старте — T-24h (30-08 21:00 UTC).
        // Идемпотентно (season_notifications) и безопасно при выключенном
        // SEASON1_NOTIFY_ENABLED: без флага живая отправка не выполняется.
        $schedule->command('season:notify-start 1')
            ->cron('0 21 30 8 *')
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('season-1-notify-start');

        // Сезон 1: закрытие 01.01.2027 00:00 MSK (UTC 21:00 31.12.2026)
        $schedule->command('season:close 1')
            ->cron('0 21 31 12 *')
            ->onOneServer()
            ->name('season-1-close');

        // Пересчёт лидерборда каждые 4 часа в период сезона
        $schedule->command('season:refresh-leaderboard')
            ->everyFourHours()
            ->when(fn () => Season::isActive())
            ->onOneServer()
            ->name('season-leaderboard-refresh');

    }

    /** schedule posts, content calendar, story queues, homework auto-open. */
    private function schedulePublishing(Schedule $schedule): void
    {
        // Ежемесячный пост «сейчас идут курсы» в ВК/ТГ (через n8n-вебхук).
        $schedule->command('schedule:post-monthly')
            ->monthlyOn(1, '10:00') // 1-е число месяца, 10:00 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('post-monthly-schedule');

        // Полный пост расписания курса в чаты обучения (H4328): ежедневный
        // свип забирает группы с расписанием, менявшимся за сутки (перенос,
        // ручная правка, перегенерация, удаление) и шлёт пост ТОЛЬКО при
        // смене текста (hash в schedule_posts). Переносы одного дня
        // схлопываются в один пост следующего дня — решение MG 07-09-2026.
        // Без флага SCHEDULE_FULL_POST команда no-op.
        $schedule->command('courses:post-schedule --due')
            ->dailyAt('10:00') // 10:00 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('post-course-full-schedule-sweep');

        // Плашки занятий: JPEG «дата + номер» на ближайшие lead_days дней.
        // 04:40 МСК — до утреннего прохода n8n «Плашки занятий», который
        // кладёт их в папки групп на Google Диске (обложки для ZOOM 1.4).
        // Перерисовывает только изменившиеся (render_hash). Без флага
        // LESSON_BANNERS команда no-op.
        $schedule->command('lesson-banners:render')
            ->dailyAt('04:40')
            ->withoutOverlapping(30)
            ->onOneServer()
            ->name('lesson-banners-render');

        // Content calendar auto-pilot (H1568, Wave 5): the tick crossposts
        // every due `scheduled` slot to TG + VK (PublishCalendarSlotJob). No-op while
        // features.content_calendar_autopilot is OFF (default).
        // 02-11-2026: every 5 min, not hourly. systema-schedule-run.sh skips a
        // whole minute while the previous schedule:run holds its flock, and
        // telegram-support:sync (everyMinute, ~64 s since 01-11) holds it into
        // the next minute — an hourly :00 tick was skipped 12 of 24 times on
        // 01-11 and a rubric post sat unpublished for hours. The command only
        // takes due slots and PublishCalendarSlotJob is unique per slot, so a
        // denser tick is harmless and a skipped one costs 5 min, not 1 h.
        $schedule->command('content:publish-due')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('publish-due-content-calendar');

        // Рубрики календаря: пустой выход в ближайшие 24 ч → одно сообщение
        // админам. No-op при выключенном features.content_calendar.
        $schedule->command('content:rubric-gaps')
            ->hourlyAt(5)
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('content-calendar-rubric-gaps');

        // Часовой VK ID токен кросспостинга календаря: refresh ротирует пару,
        // владелец один — прод. No-op, пока токен не импортирован.
        $schedule->command('vk:token-refresh')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('vk-token-refresh');

        // Канал @rusamskrtam: автопилот очереди story_posts (H3930, Phase 1).
        // Ежечасный, как content:publish-due: точность слота «09:00/19:00»
        // важнее редкости. Прод-инертен, пока features.telegram_story_publisher
        // OFF (default); photo/video строки скипаются с журналом до Phase 2.
        $schedule->command('stories:publish-due')
            ->hourly()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('publish-due-story-posts');

        // Понедельничный дайджест автопилотов (H5020, MG Q10/Q19): один
        // Markdown-файл в неделю в storage/app/marketing/ — что опубликовали
        // оба автопилота, что удержал чек-лист §2.8, состояние флагов. Читается
        // в понедельничном окне MG; только чтение таблиц + запись одного файла.
        $schedule->command('content:autopilot-digest')
            ->weeklyOn(1, '07:00') // понедельник 07:00 МСК
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('content-autopilot-monday-digest');

        // Персона @rusamskrtam: user-сториз через MadelineProto (H3964, Phase 2).
        // Тик рядом со stories:publish-due. Прод-инертен, пока
        // features.telegram_story_stories OFF (default). Открывает ЕДИНУЮ
        // MadelineProto-сессию → TTL лока выводится тем же
        // madelineSessionLockMinutes(), что у support/harvest; пропуск из-за
        // занятой сессии — норма (session_busy), повтор через час.
        $schedule->command('stories:publish-story')
            ->hourly()
            ->withoutOverlapping($this->madelineSessionLockMinutes(
                (int) config('services.telegram_story.stories_timeout_seconds', 120),
            ))
            ->onOneServer()
            ->name('publish-story-persona');

        // Read-only MTProto observation; publication and support share the
        // session lock, so a busy session simply defers the next sample.
        $schedule->command('telegram-business:story-metrics')
            ->everyTwoHours()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('collect-business-story-metrics');

        // Fill an empty Story day from the oldest held video, or release any
        // unapproved subtitle draft when its seven-day deadline arrives.
        $schedule->command('telegram-business:story-subtitles release')
            ->everyFifteenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('release-business-story-subtitles');

        // Автооткрытие приёма ДЗ после проведённого урока (H1764, волна 1).
        // Ежечасный, а не ежедневный: момент открытия посчитан точно, проход
        // лишь доносит его с задержкой не больше часа. Прод-инертна, пока
        // homework.auto_open.course_slugs пуст (значение по умолчанию).
        $schedule->command('homework:auto-open')
            ->hourly()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->name('auto-open-homework');

    }
}
