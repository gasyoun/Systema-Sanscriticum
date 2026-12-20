<?php

declare(strict_types=1);

namespace App\Filament\Resources\BookClubOrderResource\Widgets;

use App\Filament\Resources\BookClubOrderResource;
use App\Models\BookClubOrder;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FulfillmentOverview extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected static ?string $pollingInterval = null;

    protected ?string $heading = 'Сводка по всем заказам клуба';

    public static function canView(): bool
    {
        return BookClubOrderResource::canViewAny();
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(), 403);

        $counts = BookClubOrder::query()
            ->selectRaw('status, COUNT(*) AS order_count')
            ->groupBy('status')
            ->pluck('order_count', 'status');

        $total = (int) $counts->sum();
        $stats = [Stat::make('Всего заказов', $total)];
        $knownTotal = 0;
        foreach (BookClubOrder::statusOptions() as $status => $label) {
            $count = (int) $counts->get($status, 0);
            $knownTotal += $count;
            $stats[] = Stat::make($label, $count);
        }

        if ($total > $knownTotal) {
            $stats[] = Stat::make('Прочие статусы', $total - $knownTotal);
        }

        return $stats;
    }
}
