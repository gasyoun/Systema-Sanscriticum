<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Jobs\SendZapisiBotMessageJob;
use App\Models\Group;
use App\Models\Schedule;
use App\Services\Schedule\LessonSeriesInfo;
use App\Services\Schedule\ScheduleMover;
use App\Support\TelegramSendGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * H4253: ДАТИРОВАННАЯ отмена — «Отмена 23.09 и 30.10» — от преподавателя
 * (только своей группы) или staff (любой группы чата).
 *
 * Semantics (ruling MG 01-12-2026, отменяет правило 06-09 «даты убирают без
 * сдвига»): датированная отмена СДВИГАЕТ цепочку, как reply-команда
 * «Отмена занятия»: занятие и все последующие той же группы уезжают на +7 дней
 * за КАЖДУЮ названную дату (ScheduleMover::cancelAndShiftWeek с числом недель).
 * Причина — платный поток не должен молча укорачиваться, когда группа просто
 * пропускает неделю; «серия короче» — это отдельный сценарий «стоп» (H8526).
 *
 * Убрать дату БЕЗ сдвига — отдельный глагол: «Снять 08.09» (либо явное
 * «Отмена 08.09 без сдвига»). Тогда строка мягко удаляется, календарь стоит на
 * месте, поток становится короче.
 *
 * Даты — DD.MM[.YYYY] через запятую/«и»/пробел. Повторная команда гасится
 * клеймом TelegramSendGuard на сутки; все отказы (нет маппинга чата, чужая
 * группа, прошедшая дата) — только в лог.
 *
 * MG 08-09: подтверждение несёт причину (названную после «—»/«:» либо
 * авто: отпуск преподавателя / каникулы группы), следующее занятие с
 * номером «N-е из M» и строку о последнем занятии потока.
 */
final class DateAwareCancelService
{
    /**
     * Текст должен начинаться с глагола «отмена»/«отменяю»/«снять» и НЕсти
     * хотя бы одну дату. Разделитель перед датами разрешён:
     * «Отмена: 08.09» = «Отмена 08.09».
     */
    private const LEAD_PATTERN = '/^(?<verb>отмен(?:а|яю|я)|снять|снимаю|снимите)\s*[:—–]?\s*(?<tail>.+)$/u';

    private const DATE_PATTERN = '/(\d{1,2})[.\/](\d{1,2})(?:[.\/](\d{2,4}))?/u';

    private const CLAIM_TTL_SECONDS = 86400;

    /** Явные маркеры режима — приоритетнее глагола. */
    private const REMOVE_MARKER = 'без сдвига';

    private const SHIFT_MARKERS = ['со сдвигом', 'сдвигом'];

    /**
     * Распознаёт ли этот текст датированную команду (без проверки прав/чата) —
     * для CancelUsageHint: отличить «команда адресована» от «попытка мимо».
     *
     * @param  array<string, mixed>  $message
     */
    public static function matches(array $message): bool
    {
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) ($message['text'] ?? ''))));
        if ($text === '' || preg_match(self::LEAD_PATTERN, $text, $lead) !== 1) {
            return false;
        }

        [, $tail] = self::resolveMode((string) $lead['verb'], (string) $lead['tail']);

        $ignored = null;

        return self::parseDates(self::stripReason($tail, $ignored)) !== [];
    }

    public function handle(array $message): void
    {
        $chatId = $message['chat']['id'] ?? null;
        $fromId = $message['from']['id'] ?? null;
        $messageId = $message['message_id'] ?? null;
        if (! is_numeric($chatId) || ! isset($fromId, $messageId) || ! is_numeric($messageId)) {
            return;
        }

        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) ($message['text'] ?? ''))));
        if ($text === '' || preg_match(self::LEAD_PATTERN, $text, $lead) !== 1) {
            return;
        }

        [$shift, $tail] = self::resolveMode((string) $lead['verb'], (string) $lead['tail']);

        $statedReason = null;
        $dates = self::parseDates(self::stripReason($tail, $statedReason));
        if ($dates === []) {
            return;
        }
        $statedReason = CancelReasonResolver::sanitize($statedReason);

        $chatId = (string) $chatId;
        $messageId = (int) $messageId;

        $actor = app(TelegramCommandAcl::class)->resolve((int) $fromId);
        if ($actor === null) {
            return;
        }

        $group = app(TelegramGroupResolver::class)->resolve($message, $actor);
        if ($group === null) {
            Log::info('DateAwareCancel: no target group resolved, ignored', ['chat_id' => $chatId]);

            return;
        }

        // teacher-роль правит только свои группы; staff — любые.
        if (! TelegramCommandAcl::managesAll($actor['role'])) {
            $teacher = $actor['teacher'];
            if ($teacher === null || ! Group::ledBy($teacher->id)->whereKey($group->id)->exists()) {
                Log::info('DateAwareCancel: sender does not lead this group, ignored', [
                    'chat_id' => $chatId,
                    'group_id' => $group->id,
                    'role' => $actor['role'],
                    'teacher_id' => $teacher?->id,
                ]);

                return;
            }
        }

        // Второй такой же пост за сутки — подавляем (перезаход в чат, ретрай webhook).
        if (! TelegramSendGuard::claimKey('tg:dated-cancel:'.$chatId.':'.$messageId, self::CLAIM_TTL_SECONDS)) {
            Log::info('DateAwareCancel: duplicate command suppressed', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
            ]);

            return;
        }

        $mover = app(ScheduleMover::class);
        $resolved = [];
        $missing = [];
        $reason = $statedReason;

        foreach ($dates as $date) {
            $schedule = Schedule::query()
                ->where('group_id', $group->id)
                ->whereBetween('start', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
                ->orderBy('start')
                ->first();

            if ($schedule === null) {
                $missing[] = $date->format('d.m.Y');

                continue;
            }

            if ($schedule->start->isPast()) {
                Log::warning('DateAwareCancel: lesson already started, refusing', [
                    'schedule_id' => $schedule->id,
                    'start' => $schedule->start->toDateTimeString(),
                ]);
                $missing[] = $date->format('d.m.Y');

                continue;
            }

            // Причина — ровно одна главная: названная, иначе авто с первой
            // отменяемой строки (отпуск преподавателя / каникулы группы).
            $reason ??= CancelReasonResolver::resolve($schedule);
            $resolved[] = $schedule;
        }

        $done = [];
        $weeks = 0;

        if ($shift && $resolved !== []) {
            // Один каскад на N недель: N дат = N пропущенных недель. Поштучный
            // сдвиг отменил бы не те занятия (вторая дата указала бы на строку,
            // которую уже увёз первый сдвиг).
            usort($resolved, fn (Schedule $a, Schedule $b): int => $a->start <=> $b->start);
            $weeks = count($resolved);

            foreach ($resolved as $row) {
                $done[] = $row->start->format('d.m.Y');
            }

            $mover->cancelAndShiftWeek($resolved[0], $weeks);
        } else {
            foreach ($resolved as $row) {
                $mover->cancelSingle($row);
                $done[] = $row->start->format('d.m.Y');
            }
        }

        Log::info('DateAwareCancel: done', [
            'chat_id' => $chatId,
            'group_id' => $group->id,
            'mode' => $shift ? 'shift' : 'remove',
            'weeks' => $weeks,
            'cancelled' => $done,
            'missing' => $missing,
            'role' => $actor['role'],
        ]);

        if ($done === [] && $missing === []) {
            return;
        }

        // MG 08-09: подтверждение озвучивает следующее занятие («N-е из M»),
        // последнее занятие потока и причину. Ничего не отменено — только отказ.
        $next = $done !== [] ? LessonSeriesInfo::nextRowAfter((int) $group->id, now()) : null;
        $seriesEnded = $done !== [] && $next === null;

        $notice = $shift && $done !== []
            ? CancelNoticeRenderer::buildDatedShifted(
                $done,
                $missing,
                max(1, $weeks),
                $next?->start,
                $next !== null ? LessonSeriesInfo::number($next->title) : null,
                LessonSeriesInfo::totalForGroup((int) $group->id),
                LessonSeriesInfo::lastRowForGroup((int) $group->id)?->start,
                $reason,
                $seriesEnded,
            )
            : CancelNoticeRenderer::buildDated(
                $done,
                $missing,
                $next?->start,
                $next !== null ? LessonSeriesInfo::number($next->title) : null,
                LessonSeriesInfo::totalForGroup((int) $group->id),
                LessonSeriesInfo::lastRowForGroup((int) $group->id)?->start,
                $reason,
                $seriesEnded,
            );

        SendZapisiBotMessageJob::dispatch($chatId, $notice);

        // Пилот подтверждения расписания: после правки сразу шлём обновлённый
        // черновик на подтверждение, не дожидаясь суточного свипа.
        if ($done !== [] && ScheduleConfirmService::pilotGroup($group)) {
            app(ScheduleConfirmService::class)->draft($group, force: true);
        }
    }

    /**
     * Режим команды: «снять…» — убрать без сдвига; «отмена…» — сдвиг.
     * Явный маркер в тексте приоритетнее глагола: «Отмена 08.09 без сдвига»,
     * «Снять 08.09 со сдвигом». Маркеры вырезаются из хвоста, чтобы не попасть
     * в причину при разборе «—».
     *
     * @return array{0: bool, 1: string} [сдвигать?, хвост без маркеров]
     */
    private static function resolveMode(string $verb, string $tail): array
    {
        $shift = ! in_array($verb, ['снять', 'снимаю', 'снимите'], true);

        if (str_contains($tail, self::REMOVE_MARKER)) {
            $shift = false;
        } elseif (array_filter(self::SHIFT_MARKERS, fn (string $marker): bool => str_contains($tail, $marker)) !== []) {
            $shift = true;
        }

        $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace(
            [self::REMOVE_MARKER, ...self::SHIFT_MARKERS],
            ' ',
            $tail,
        )));

        return [$shift, $clean];
    }

    /**
     * Отделяет причину от хвоста дат: «08.09 и 30.10 — гос. каникулы» →
     * даты «08.09 и 30.10», причина «гос. каникулы». «: 08.09 и 30.10» —
     * двоеточие-префикс перед датами, причины нет. Без разделителя —
     * хвост как есть.
     */
    private static function stripReason(string $tail, ?string &$reason): string
    {
        if (preg_match('/^(.*?)\s*[:—–]\s*(.+)$/u', $tail, $m) !== 1) {
            return $tail;
        }

        $left = trim($m[1]);
        $right = trim($m[2]);

        $leftHasDates = preg_match(self::DATE_PATTERN, $left) === 1;
        $rightHasDates = preg_match(self::DATE_PATTERN, $right) === 1;

        if ($leftHasDates) {
            $reason = $right;

            return $left;
        }

        if ($rightHasDates) {
            return $right;
        }

        return $tail;
    }

    /**
     * @return array<int, Carbon>
     */
    public static function parseDates(string $tail): array
    {
        if (preg_match_all(self::DATE_PATTERN, $tail, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $dates = [];
        foreach ($matches as $m) {
            $day = (int) $m[1];
            $month = (int) $m[2];
            if ($day < 1 || $day > 31 || $month < 1 || $month > 12) {
                continue;
            }

            if (isset($m[3]) && $m[3] !== '') {
                $year = (int) $m[3];
                $year = $year < 100 ? 2000 + $year : $year;
                $date = Carbon::create($year, $month, $day);
            } else {
                $date = Carbon::create((int) date('Y'), $month, $day);
                // Сегодня (даже 00:00) НЕ уезжает в следующий год — «отмена»
                // сегодняшнего занятия легитимна. Уезжает только строго прошлое.
                if ($date->toDateString() < now()->toDateString()) {
                    $date->addYear();
                }
            }

            // Отсекаем календарное переполнение (31.02) и дубли из текста.
            if ($date->day !== $day || $date->month !== $month) {
                continue;
            }

            $key = $date->toDateString();
            if (! isset($dates[$key])) {
                $dates[$key] = $date->startOfDay();
            }
        }

        return array_values($dates);
    }
}
