<?php

namespace App\Filament\Exports;

use App\Models\Lesson;
use App\Support\FormulaGuard;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class LessonExporter extends Exporter
{
    protected static ?string $model = Lesson::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('course.id')->label('ID Курса')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('course.title')->label('Название Курса')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('id')->label('ID Урока')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('block_number')->label('Номер блока')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
            ExportColumn::make('title')->label('Название Урока')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Экспорт уроков завершен. Выгружено строк: '.number_format($export->successful_rows).'.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' Строк с ошибками: '.number_format($failedRowsCount).'.';
        }

        return $body;
    }
}
