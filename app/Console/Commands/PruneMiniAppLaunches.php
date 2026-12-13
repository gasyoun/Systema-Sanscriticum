<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MiniAppLaunch;
use Illuminate\Console\Command;

/**
 * Хранение журнала запусков мини-приложения — 90 дней (план data.md §2.1).
 * Запускается планировщиком ежедневно; повторный прогон идемпотентен.
 */
class PruneMiniAppLaunches extends Command
{
    protected $signature = 'miniapp:prune-launches {--days=90 : Хранить запуски не старше N дней}';

    protected $description = 'Удаляет записи журнала запусков мини-приложения старше заданного срока';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $deleted = MiniAppLaunch::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info("miniapp: удалено строк журнала запусков: {$deleted}");

        return self::SUCCESS;
    }
}
