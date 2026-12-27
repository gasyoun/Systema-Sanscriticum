<?php

declare(strict_types=1);

namespace App\Filament\Pages\Rq4Study;

use App\Models\Rq4Participant;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * H1005 -- RQ4 study enrollment stats, admin-only. Built so a human without
 * SSH to the production server (MG doesn't have it -- only the deploy
 * contractor does, per docs/deploy.md) can still check enrollment numbers
 * themselves via the admin panel, no artisan command needed.
 */
class Rq4StudyStatsWidget extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return RoleGate::any(Roles::ADMIN, Roles::SUPER_ADMIN);
    }

    protected static ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $counts = Rq4Participant::query()
            ->selectRaw(<<<'SQL'
                COUNT(*) AS total,
                COUNT(CASE WHEN arm = ? THEN 1 END) AS arm_a,
                COUNT(CASE WHEN arm = ? THEN 1 END) AS arm_b,
                COUNT(pre_test_completed_at) AS pre_test_done,
                COUNT(post_test_completed_at) AS post_test_done,
                COUNT(retention_test_completed_at) AS retention_done,
                COUNT(CASE WHEN retention_due_at IS NOT NULL AND retention_test_completed_at IS NULL THEN 1 END) AS retention_awaited
                SQL, [Rq4Participant::ARM_ON_RAMP, Rq4Participant::ARM_TALMUD])
            ->selectSub(
                Rq4Participant::query()->retentionReminderDue()->selectRaw('COUNT(*)'),
                'retention_due_now',
            )
            ->toBase()
            ->first();

        $total = (int) $counts->total;
        $armA = (int) $counts->arm_a;
        $armB = (int) $counts->arm_b;
        $preTestDone = (int) $counts->pre_test_done;
        $postTestDone = (int) $counts->post_test_done;
        $retentionDone = (int) $counts->retention_done;
        $retentionExpected = $retentionDone + (int) $counts->retention_awaited;
        $retentionDueNow = (int) $counts->retention_due_now;

        return [
            Stat::make('Записалось всего', (string) $total)
                ->description("Группа A (on-ramp): {$armA} · Группа B (Талмуд): {$armB}")
                ->color('primary'),
            Stat::make('Прошли 1-й тест', (string) $preTestDone)
                ->description($total > 0 ? round(100 * $preTestDone / $total).'% от записавшихся' : '—')
                ->color('info'),
            Stat::make('Прошли 2-й тест', (string) $postTestDone)
                ->description($preTestDone > 0 ? round(100 * $postTestDone / $preTestDone).'% от прошедших 1-й' : '—')
                ->color('info'),
            Stat::make('Прошли тест через 4 недели', (string) $retentionDone)
                ->description($retentionExpected > 0 ? "{$retentionDone} из {$retentionExpected} ожидаемых" : 'пока никто не должен')
                ->color($retentionDone > 0 ? 'success' : 'gray'),
            Stat::make('Ожидают напоминания сейчас', (string) $retentionDueNow)
                ->description('срок настал, напоминание ещё не отправлено')
                ->color($retentionDueNow > 0 ? 'warning' : 'success'),
        ];
    }
}
