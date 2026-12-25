<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\CertificateMilestone;
use App\Models\User;
use App\Support\FormulaGuard;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

/**
 * H3914: CSV-выгрузка отчёта «невыданные дипломы/сертификаты» для куратора.
 * Ряд экспорта = строка отчёта (студент × веха × итерация) из
 * UnissuedCertificatesReport::query() — только чтение.
 */
class UnissuedCertificatesExporter extends Exporter
{
    protected static ?string $model = User::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')->label('ID студента')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('name')->label('Имя')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('email')->label('Email')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('phone')->label('Телефон')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('telegram_id')->label('TG')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('vk_id')->label('VK')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('course_title')->label('Курс')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('document_type')
                ->label('Документ')
                ->formatStateUsing(fn (string $state): mixed => FormulaGuard::exportState(
                    CertificateMilestone::DOCUMENT_TYPES[$state] ?? $state
                )),

            ExportColumn::make('milestone_title')->label('Веха')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('group_name')->label('Группа')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('trigger_date')->label('Триггер созрел')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('occurrence')->label('Итерация')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Экспорт «невыданные дипломы» завершён, обработано '.number_format($export->successful_rows).' записей.';
        if ($failed = $export->getFailedRowsCount()) {
            $body .= ' Не удалось экспортировать '.number_format($failed).' строк.';
        }

        return $body;
    }
}
