<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\Teacher;
use App\Services\TeacherSalaryService;
use App\Support\FormulaGuard;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

/**
 * Экспорт сводной ведомости «Зарплаты» по преподавателям за выбранный
 * в фильтре месяц; без опции периода — текущий месяц.
 */
class TeacherSalariesExporter extends Exporter
{
    protected static ?string $model = Teacher::class;

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $summary = null;

    private static ?string $summaryPeriod = null;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('ID')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('name')->label('Преподаватель')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('courses_count')
                ->label('Курсов')
                ->state(fn (Teacher $r, array $options): int => self::row($r, $options)['courses_count'] ?? 0)
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('earned_period')
                ->label('Начислено за месяц, ₽')
                ->state(fn (Teacher $r, array $options): string => number_format(self::row($r, $options)['earned_period_gross'] ?? 0, 2, '.', ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('returns_period')
                ->label('Возвраты за месяц, ₽')
                ->state(fn (Teacher $r, array $options): string => number_format(self::row($r, $options)['returns_period'] ?? 0, 2, '.', ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('earned_all_time')
                ->label('Начислено всего, ₽')
                ->state(fn (Teacher $r, array $options): string => number_format(self::row($r, $options)['earned_all_time'] ?? 0, 2, '.', ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('paid_all_time')
                ->label('Выплачено всего, ₽')
                ->state(fn (Teacher $r, array $options): string => number_format(self::row($r, $options)['paid_all_time'] ?? 0, 2, '.', ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('balance')
                ->label('К выплате, ₽')
                ->state(fn (Teacher $r, array $options): string => number_format(self::row($r, $options)['balance'] ?? 0, 2, '.', ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Экспорт ведомости завершён, обработано '.number_format($export->successful_rows).' преподавателей.';
        if ($failed = $export->getFailedRowsCount()) {
            $body .= ' Не удалось экспортировать '.number_format($failed).' строк.';
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(Teacher $teacher, array $options = []): array
    {
        $period = (string) ($options['period'] ?? now()->format('Y-m'));
        if (self::$summary === null || self::$summaryPeriod !== $period) {
            self::$summary = app(TeacherSalaryService::class)->summaryForAll($period);
            self::$summaryPeriod = $period;
        }

        return self::$summary[$teacher->id] ?? [];
    }
}
