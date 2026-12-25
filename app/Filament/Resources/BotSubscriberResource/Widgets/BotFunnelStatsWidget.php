<?php

declare(strict_types=1);

namespace App\Filament\Resources\BotSubscriberResource\Widgets;

use App\Services\OpenLessonCards\OpenLessonFunnelReport;
use App\Support\RoleGate;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Воронка в цифрах: аудитория → «Участвовать» → подписка → анкета → лид. */
class BotFunnelStatsWidget extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return RoleGate::adminOnly();
    }

    protected static ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected function getColumns(): int
    {
        return 5;
    }

    protected function getStats(): array
    {
        ['steps' => $steps, 'audience' => $audience] = app(OpenLessonFunnelReport::class)->snapshot();

        return array_map(function (array $step) use ($audience): Stat {
            $description = $step['key'] === 'audience'
                ? "/start: {$audience['started']} · заблокировали: {$audience['blocked']}"
                : "{$step['percent']}% от предыдущего шага";

            return Stat::make($step['label'], (string) $step['count'])
                ->description($description)
                ->color($step['key'] === 'lead' ? 'success' : 'gray');
        }, $steps);
    }
}
