<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Group;
use App\Services\Telegram\ScheduleConfirmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Отправить черновик расписания на подтверждение преподавателю после изменения
 * расписания ЛЮБЫМ путём (админка, консоль, генератор, Telegram-команды).
 *
 * Дедуплицируется по группе на $uniqueFor секунд: пачка правок одной группы
 * (каскад, перегенерация) даёт один черновик, а не N. Итоговый `draft(force:false)`
 * дополнительно сверяется с хешем последней отправленной версии — неизменённое
 * расписание черновик не шлёт.
 */
class NotifyScheduleConfirmDraft implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** Пачка правок одной группы в пределах полутора минут — один черновик. */
    public int $uniqueFor = 90;

    public function __construct(public readonly int $groupId)
    {
        $this->onQueue('webhooks');
    }

    public function uniqueId(): string
    {
        return 'schedule-confirm-draft:'.$this->groupId;
    }

    public function handle(): void
    {
        $group = Group::find($this->groupId);
        if ($group === null) {
            return;
        }

        app(ScheduleConfirmService::class)->draft($group, force: false);
    }
}
