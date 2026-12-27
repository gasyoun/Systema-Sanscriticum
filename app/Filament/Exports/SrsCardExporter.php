<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Filament\Imports\SrsCardImporter;
use App\Models\SrsCard;
use App\Support\FormulaGuard;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

/**
 * CSV export of SRS cards for backup and optional re-upload to Memrise
 * (H2055 / teacher workflow: Systema is source of truth).
 *
 * Columns match {@see SrsCardImporter} plus deck slug
 * for human-readable Memrise bulk tools.
 */
class SrsCardExporter extends Exporter
{
    protected static ?string $model = SrsCard::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('ID карточки')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('deck_id')
                ->label('ID колоды')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('deck.name')
                ->label('Колода')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('deck.slug')
                ->label('Slug колоды')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('devanagari')
                ->label('Деванагари')
                ->state(fn (SrsCard $record): string => (string) (data_get($record->fields, 'devanagari') ?? ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('iast')
                ->label('IAST')
                ->state(fn (SrsCard $record): string => (string) (data_get($record->fields, 'iast') ?? ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('cyrillic')
                ->label('Кириллица')
                ->state(fn (SrsCard $record): string => (string) (data_get($record->fields, 'cyrillic') ?? ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('translation')
                ->label('Перевод')
                ->state(fn (SrsCard $record): string => (string) (data_get($record->fields, 'translation') ?? ''))
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('direction')
                ->label('Направление')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('source_word_id')
                ->label('ID слова словаря')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('alt_answers_json')
                ->label('Варианты ответа (JSON)')
                ->state(function (SrsCard $record): string {
                    $answers = $record->fields['alt_answers'] ?? $record->fields['alts'] ?? null;

                    return $answers === null ? '' : json_encode($answers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Экспорт SRS-карточек готов. Строк: '.number_format($export->successful_rows).'.';

        if ($failed = $export->getFailedRowsCount()) {
            $body .= ' Ошибок: '.number_format($failed).'.';
        }

        return $body;
    }
}
