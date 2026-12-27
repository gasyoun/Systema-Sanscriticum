<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Group;
use App\Models\MarketingSetting;
use App\Models\Schedule;
use App\Services\Access\StudentScheduleVisibility;
use App\Support\Timezone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * P0 автоматизации «Отдела заботы»: за N минут до занятия постит ссылку
 * подключения ОДНИМ сообщением в Telegram-чат группы (в отличие от
 * classes:remind-upcoming, который шлет персональные ЛС каждому студенту).
 *
 * Снимает самый механический класс вопросов из анализа чата (Zoom-ссылка,
 * «где ссылка», часть «когда занятие»). Ничего не шлет, если:
 *  - выключен env-рубильник CLASS_LINK_AUTOPOST (config('features.class_link_autopost'), деплой-уровень);
 *  - выключен флаг class_link_autopost_enabled (MarketingSetting, админка);
 *  - у группы не задан telegram_chat_id;
 *  - у занятия нет ни своей ссылки, ни zoom_join_url, ни course.zoom_link;
 *  - по занятию уже ушло напоминание @zapisi_ORSbot (zapisi_reminded_at) —
 *    взаимная дубль-гвардия с zapisi:remind-classes: один «Скоро занятие» на чат.
 * Дедуп — schedules.group_link_posted_at (сбрасывается при переносе start).
 */
class PostClassLinkToGroupChat extends Command
{
    protected $signature = 'classes:post-group-link {--minutes= : За сколько минут до старта постить (по умолчанию — из настроек админки)}';

    protected $description = 'Постит ссылку на занятие в Telegram-чат группы за N минут до старта, один раз на событие.';

    public function handle(): int
    {
        if (! config('features.class_link_autopost')) {
            $this->info('Авто-постинг ссылки в чат группы выключен env-рубильником CLASS_LINK_AUTOPOST — пропуск.');

            return self::SUCCESS;
        }

        $settings = MarketingSetting::cached();
        if ($settings && ! $settings->class_link_autopost_enabled) {
            $this->info('Авто-постинг ссылки в чат группы отключен в настройках — пропуск.');

            return self::SUCCESS;
        }

        $lead = $this->option('minutes') !== null
            ? (int) $this->option('minutes')
            : (int) ($settings?->class_link_autopost_lead_minutes ?? 15);
        $lead = max(1, $lead);

        $schedules = Schedule::query()
            ->with(['group', 'course'])
            ->whereNotNull('group_id')
            ->whereBetween('start', [now(), now()->addMinutes($lead)])
            ->orderBy('id')
            ->get()
            // Дедуп по своей метке — только по СВЕЖЕЙ: метка, оставшаяся от прежней
            // даты строки (инцидент 04-11-2026, гр.62), не должна глушить занятие.
            ->reject(fn (Schedule $s): bool => $s->hasFreshReminderMark('group_link_posted_at'))
            ->each(function (Schedule $s): void {
                if ($s->hasStaleReminderMark('group_link_posted_at')) {
                    Log::warning('classes:post-group-link: stale group_link_posted_at ignored', [
                        'schedule_id' => $s->id,
                        'start' => $s->start?->toDateTimeString(),
                        'mark' => (string) $s->group_link_posted_at,
                    ]);
                }
            })
            ->values();

        $posted = 0;

        // Инцидент 11-09-2026 (курс 348): две живые строки на один слот не должны
        // дать два поста — группируем по (группа, старт): один пост на слот,
        // помечаются все строки слота. Зеркало той же группировки в zapisi:remind-classes.
        $slots = $schedules->groupBy(fn (Schedule $s): string => ($s->group_id ?? 0).':'.($s->start?->format('Y-m-d H:i') ?? ''));

        foreach ($slots as $slotRows) {
            $rows = $slotRows->sortBy('id')->values();
            $schedule = $rows->first();
            $group = $schedule->group;

            // Нет чата группы — постить некуда; НЕ помечаем как отправленное,
            // чтобы после заполнения telegram_chat_id ссылка все же ушла.
            if ($group === null || empty($group->telegram_chat_id)) {
                continue;
            }

            // H8526: мёртвая группа — ссылки в архивированный чат не постим.
            if ($group->status === Group::STATUS_ARCHIVED) {
                continue;
            }

            // Архивный курс: ссылку в чат не постим и не помечаем.
            if (! StudentScheduleVisibility::courseOpen($schedule)) {
                continue;
            }

            // Приоритет: своя ссылка занятия → авто-Zoom этой сессии → общая ссылка курса.
            $link = $schedule->zoom_join_url ?: ($schedule->link ?: $schedule->course?->zoom_link);
            if (empty($link)) {
                continue;
            }

            // Дубль-гвардия (диагноз 26-08-2026): zapisi:remind-classes уже отправил
            // «Скоро занятие» в ЭТОТ же чат группы (T-60 против наших T-15) — второй
            // пост от другого бота студенты читают как повтор. Пропускаем без пометки:
            // колонки обеих команд сбрасываются при переносе start, так что при
            // переносе занятия автопостинг снова станет активен наравне с zapisi.
            if ($rows->contains(fn (Schedule $r): bool => $r->hasFreshReminderMark('zapisi_reminded_at'))) {
                continue;
            }

            // H4846: чат группы — зона @zapisi_ORSbot; основной бот в чатах
            // обучения не состоит (прод-проба 15-09-2026: 0/33), его пост = 400.
            SendZapisiBotMessageJob::dispatch(
                (string) $group->telegram_chat_id,
                $this->buildText($schedule, $link),
            );

            foreach ($rows as $row) {
                $row->update(['group_link_posted_at' => now()]);
            }

            $posted++;
        }

        $this->info("Ссылок на занятие отправлено в чаты групп: {$posted}.");

        return self::SUCCESS;
    }

    private function buildText(Schedule $schedule, string $link): string
    {
        $title = htmlspecialchars(filled($schedule->title) ? $schedule->title : 'Занятие', ENT_QUOTES, 'UTF-8');
        $link = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
        $day = Timezone::reminderDay($schedule->start);
        $time = $schedule->start->format('H:i');

        return "🔔 <b>Скоро занятие</b>\n\n"
            ."Намасте! Занятие <b>«{$title}»</b> начнется {$day} в <b>{$time}</b> (МСК).\n\n"
            ."<a href=\"{$link}\">Подключиться к занятию</a>";
    }
}
