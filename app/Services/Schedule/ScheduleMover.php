<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Jobs\NotifyScheduleConfirmDraft;
use App\Models\Schedule;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Перенос и отмена занятий в расписании.
 *
 * Два режима:
 *  - reschedule: двигает только выбранное занятие;
 *  - cancelAndShiftWeek: освобождает слот и сдвигает это + все последующие
 *    занятия той же группы (group_id, start >= текущего) на +7 дней.
 */
final class ScheduleMover
{
    /**
     * Перенос одного занятия на новую дату/время.
     * Если $newEnd не задан, сохраняется прежняя длительность (при наличии end).
     */
    public function reschedule(Schedule $schedule, Carbon $newStart, ?Carbon $newEnd = null): Schedule
    {
        // Инцидент 11-09-2026 (курс 348, «Бхагавадгита 4 цикл»): занятие перенесли
        // на слот, где уже жила другая строка серии, — обе строки вошли в T-60 окно
        // и студенты получили два «Скоро занятие» с разницей в номер титула.
        // Перенос на занятый слот своей группы — громкая ошибка, а не тихий дубль.
        if ($schedule->group_id !== null) {
            $occupied = Schedule::query()
                ->where('group_id', $schedule->group_id)
                ->where('id', '!=', $schedule->id)
                ->where('start', $newStart)
                ->first();

            if ($occupied !== null) {
                throw new InvalidArgumentException(sprintf(
                    'Слот %s группы #%d уже занят занятием #%d («%s») — студенты получат два напоминания в один слот. Сначала перенесите или удалите строку #%d.',
                    $newStart->format('d.m.Y H:i'),
                    $schedule->group_id,
                    $occupied->id,
                    $occupied->title ?: 'Занятие',
                    $occupied->id,
                ));
            }
        }

        if ($newEnd === null && $schedule->end !== null && $schedule->start !== null) {
            $minutes = $schedule->start->diffInMinutes($schedule->end);
            $newEnd = $newStart->copy()->addMinutes(max(1, (int) $minutes));
        }

        $oldStart = $schedule->start?->copy();
        $schedule->start = $newStart;
        $schedule->end = $newEnd;
        if ($oldStart !== null) {
            $this->rewriteEmbeddedDates($schedule, $oldStart, $newStart);
        }
        // Обычный save: model updating() сбросит lifecycle; observer уйдёт в n8n (одно событие).
        $schedule->save();

        return $schedule->refresh();
    }

    /**
     * Отмена занятия: this + subsequent той же группы получают +7 дней.
     * Слот исходной даты освобождается. ID строк сохраняются.
     *
     * $weeks > 1 — каскад на несколько недель сразу: датированная команда
     * «Отмена 07.12 и 14.12» отменяет N дат одной операцией, и цепочка должна
     * уехать ровно на N недель (иначе вторая дата сдвинула бы уже сдвинутую
     * строку и отменила не то занятие).
     *
     * @return int число сдвинутых записей
     */
    public function cancelAndShiftWeek(Schedule $schedule, int $weeks = 1): int
    {
        $weeks = max(1, $weeks);

        if ($schedule->group_id === null) {
            throw new InvalidArgumentException(
                'Отмена с каскадом доступна только для занятий с привязанной группой.'
            );
        }

        if ($schedule->start === null) {
            throw new InvalidArgumentException('У занятия не задана дата начала.');
        }

        $shifted = (int) DB::transaction(function () use ($schedule, $weeks): int {
            $chain = $this->chainQuery($schedule)->lockForUpdate()->get();

            // Пред-существующая коллизия внутри цепочки (две живые строки в одном
            // слоте) сдвигается как есть и воспроизводится каждую неделю дальше.
            // Отказываем громко — данные должен чинить человек, не каскад.
            $clashes = $chain
                ->groupBy(fn (Schedule $row): string => $row->start?->format('Y-m-d H:i') ?? '')
                ->filter(fn ($rows): bool => $rows->count() > 1);

            if ($clashes->isNotEmpty()) {
                throw new InvalidArgumentException(sprintf(
                    'В цепочке уже есть два занятия в одном слоте (%s) — сдвиг на %d нед. размножит коллизию. Разрешите дубль (удалите или перенесите одну строку) и повторите отмену.',
                    $clashes->keys()->implode('; '),
                    $weeks,
                ));
            }

            foreach ($chain as $row) {
                $this->shiftRowByWeeks($row, $weeks);
            }

            return $chain->count();
        });

        // Каскад идёт через saveQuietly (обсервер не срабатывает) — уведомляем
        // о черновике явно. Дешёвый гейт по флагу, сам джоб ещё раз фильтрует
        // allowlist и дедуплицируется по группе.
        if ($shifted > 0 && $schedule->group_id !== null
            && config('services.telegram_zapisi.schedule_confirm_enabled', false)) {
            NotifyScheduleConfirmDraft::dispatch($schedule->group_id);
        }

        return $shifted;
    }

    /**
     * Сколько записей попадёт под каскад (для confirmation-modal).
     */
    public function countChain(Schedule $schedule): int
    {
        if ($schedule->group_id === null || $schedule->start === null) {
            return 0;
        }

        return $this->chainQuery($schedule)->count();
    }

    /**
     * H4253: отмена ОДНОГО занятия БЕЗ сдвига цепочки (датированная команда
     * «Отмена 23.09» в чате группы). Строка мягко удаляется; остальные
     * занятия группы остаются на своих датах, слот просто исчезает.
     */
    public function cancelSingle(Schedule $schedule): bool
    {
        if ($schedule->group_id === null) {
            throw new InvalidArgumentException(
                'Отмена без сдвига доступна только для занятий с привязанной группой.'
            );
        }

        if ($schedule->start === null) {
            throw new InvalidArgumentException('У занятия не задана дата начала.');
        }

        return (bool) DB::transaction(function () use ($schedule): bool {
            return $schedule->delete();
        });
    }

    /**
     * Цепочка: та же группа, start >= выбранного (включая само занятие).
     *
     * @return Builder<Schedule>
     */
    private function chainQuery(Schedule $schedule)
    {
        return Schedule::query()
            ->where('group_id', $schedule->group_id)
            ->where('start', '>=', $schedule->start)
            ->orderBy('start');
    }

    private function shiftRowByWeeks(Schedule $row, int $weeks): void
    {
        $oldStart = $row->start?->copy();
        $newStart = $row->start?->copy()->addWeeks($weeks);
        $newEnd = $row->end?->copy()->addWeeks($weeks);

        if ($newStart === null) {
            return;
        }

        $row->start = $newStart;
        $row->end = $newEnd;

        if ($oldStart !== null) {
            $this->rewriteEmbeddedDates($row, $oldStart, $newStart);
        }

        $this->resetLifecycle($row);

        // saveQuietly: каскад 20–60 save() иначе бьёт n8n webhook N раз с timeout.
        // Lifecycle сбрасываем явно — quietly обходит model updating().
        $row->saveQuietly();
    }

    /**
     * Шаблон генератора кладёт {DATE} как d.m.y в title/description —
     * после сдвига даты в тексте устаревают.
     */
    private function rewriteEmbeddedDates(Schedule $row, Carbon $oldStart, Carbon $newStart): void
    {
        $replacements = [
            $oldStart->format('d.m.y') => $newStart->format('d.m.y'),
            $oldStart->format('d.m.Y') => $newStart->format('d.m.Y'),
        ];

        foreach (['title', 'description'] as $field) {
            $value = $row->{$field};
            if (! is_string($value) || $value === '') {
                continue;
            }
            $row->{$field} = strtr($value, $replacements);
        }
    }

    /**
     * Сброс меток «уже напомнили» + per-occurrence Zoom (слот сменил дату).
     * link / zoom_meeting_id не трогаем — единая ссылка курса.
     */
    private function resetLifecycle(Schedule $row): void
    {
        $row->reminded_at = null;
        $row->absent_notified_at = null;
        $row->group_link_posted_at = null;
        $row->zapisi_reminded_at = null;
        $row->zoom_occurrence_uuid = null;
        $row->zoom_recording_url = null;
        $row->zoom_recording_received_at = null;
    }
}
