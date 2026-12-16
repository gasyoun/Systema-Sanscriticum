<?php

namespace App\Observers;

use App\Jobs\NotifyScheduleConfirmDraft;
use App\Models\Group;
use App\Models\Schedule;
use App\Services\Telegram\ScheduleConfirmService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ScheduleObserver
{
    /**
     * Срабатывает, когда создано новое событие
     */
    public function created(Schedule $schedule): void
    {
        $this->sendToN8n('create', $schedule);
        $this->notifyConfirmDraft($schedule);
    }

    /**
     * Срабатывает, когда событие обновлено
     */
    public function updated(Schedule $schedule): void
    {
        $this->sendToN8n('update', $schedule);

        // Черновик на подтверждение — только когда изменилось СОДЕРЖАНИЕ
        // расписания, а не служебные метки (reminded_at, zoom-синки и т.п.).
        if ($schedule->wasChanged(['group_id', 'start', 'end', 'title', 'description', 'is_overview'])) {
            $this->notifyConfirmDraft($schedule);
        }
    }

    /**
     * Срабатывает, когда событие удалено
     */
    public function deleted(Schedule $schedule): void
    {
        $this->sendToN8n('delete', $schedule);
        $this->notifyConfirmDraft($schedule);
    }

    /** Мягкое восстановление строки тоже меняет пост расписания. */
    public function restored(Schedule $schedule): void
    {
        $this->notifyConfirmDraft($schedule);
    }

    /**
     * После изменения расписания любой дорожкой (админка/консоль/генератор)
     * преподаватель пилот-группы должен получить обновлённый черновик на
     * подтверждение. Дедуп по группе — в самом джобе (ShouldBeUnique).
     */
    private function notifyConfirmDraft(Schedule $schedule): void
    {
        if ($schedule->group_id === null) {
            return;
        }

        $group = $schedule->group ?? Group::find($schedule->group_id);
        if ($group === null || ! ScheduleConfirmService::pilotGroup($group)) {
            return;
        }

        NotifyScheduleConfirmDraft::dispatch($schedule->group_id);
    }

    /**
     * Метод отправки данных.
     *
     * URL — из N8N_SCHEDULE_SHEET_WEBHOOK (тот же, что у кнопки выгрузки в
     * ListSchedules). Обязательно PRODUCTION-URL n8n (/webhook/...) активного
     * workflow: захардкоженный ранее /webhook-test/... живёт только пока в
     * редакторе n8n нажат «Execute workflow» → в проде каждый CRUD расписания
     * стабильно ловил 404. Пусто → интеграция выключена, не шлём ничего.
     */
    private function sendToN8n(string $action, Schedule $schedule): void
    {
        $webhookUrl = (string) config('services.n8n.schedule_sheet_webhook');
        if ($webhookUrl === '') {
            // H5298: was a silent return — the integration being deliberately
            // off must stay machine-distinguishable from "sent, got no
            // response" or a future accidental misconfiguration going quiet.
            Log::info('schedule_observer.n8n_not_supported', [
                'action' => $action,
                'schedule_id' => $schedule->id,
                'state' => 'not_supported',
                'hint' => 'services.n8n.schedule_sheet_webhook empty — n8n sync intentionally off',
            ]);

            return;
        }

        try {
            // ДОБАВИЛИ timeout(2) — ждать не более 2 секунд
            // ДОБАВИЛИ retry(2, 100) — если ошибка, попробовать еще 2 раза с паузой 100мс
            Http::timeout(2)
                ->retry(2, 100)
                ->post($webhookUrl, [
                    'action' => $action,
                    'id' => $schedule->id,
                    'title' => $schedule->title,
                    'start' => $schedule->start->format('d.m.Y H:i'),
                    'group' => $schedule->group ? $schedule->group->name : 'Все',
                    'description' => $schedule->description,
                ]);
        } catch (\Exception $e) {
            // Логируем ошибку, но НЕ ЛОМАЕМ работу админки
            Log::error('n8n webhook error: '.$e->getMessage());
        }
    }
}
