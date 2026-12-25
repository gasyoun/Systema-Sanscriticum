<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\TeacherPayout;
use App\Services\TeacherSalaryService;
use App\Support\FormulaGuard;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

/**
 * Экспорт истории выплат преподавателям (раздел «История выплат»).
 */
class TeacherPayoutsExporter extends Exporter
{
    protected static ?string $model = TeacherPayout::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('ID')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('teacher.name')->label('Преподаватель')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('amount')
                ->label('Сумма, ₽')
                ->state(fn (TeacherPayout $r): string => number_format((float) $r->amount, 2, '.', ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('paid_at')
                ->label('Дата выплаты')
                ->state(fn (TeacherPayout $r): ?string => $r->paid_at?->format('d.m.Y'))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('period_month')->label('Период')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('course.title')->label('Курс')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('salary_type')
                ->label('Схема (снимок)')
                ->state(fn (TeacherPayout $r): string => TeacherSalaryService::salaryTypeLabel($r->salary_type))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('salary_value')->label('Ставка (снимок)')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('comment')->label('Комментарий')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Экспорт выплат завершён, обработано '.number_format($export->successful_rows).' записей.';
        if ($failed = $export->getFailedRowsCount()) {
            $body .= ' Не удалось экспортировать '.number_format($failed).' строк.';
        }

        return $body;
    }
}
