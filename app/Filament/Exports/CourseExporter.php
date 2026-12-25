<?php

declare(strict_types=1);

namespace App\Filament\Exports;

use App\Models\Course;
use App\Support\FormulaGuard;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class CourseExporter extends Exporter
{
    protected static ?string $model = Course::class;

    public static function getColumns(): array
    {
        $columns = [
            ExportColumn::make('id')
                ->label('ID')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('title')
                ->label('Название')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('slug')
                ->label('URL (slug)')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('description')
                ->label('Описание')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
        ];

        // Ссылка на чат есть в форме курса, которую открывают админ и
        // преподаватель своего курса. Куратор карточку не редактирует.
        if (RoleGate::any(Roles::ADMIN, Roles::TEACHER)) {
            $columns[] = ExportColumn::make('chat_url')
                ->label('Ссылка на чат')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state));
        }

        $columns[] = ExportColumn::make('lessons_count')
            ->label('Кол-во уроков')
            ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state));

        $columns[] = ExportColumn::make('hours_count')
            ->label('Академ. часов')
            ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state));

        // Схема и ставка на форме курса — только админу.
        if (RoleGate::adminOnly()) {
            $columns[] = ExportColumn::make('salary_type')
                ->label('Схема ЗП')
                ->formatStateUsing(fn (?string $state): mixed => FormulaGuard::exportState(match ($state) {
                    'percent' => 'Процент от продаж',
                    'fix_per_student' => 'Фикс за студента',
                    'fix_total' => 'Фикс за курс',
                    'percent_per_block' => 'Процент с блока',
                    'fix_per_block' => 'Фикс за блок',
                    default => '—',
                }));

            $columns[] = ExportColumn::make('salary_value')
                ->label('Ставка')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state));
        }

        return array_merge($columns, [

            ExportColumn::make('is_visible')
                ->label('Виден на сайте')
                ->formatStateUsing(fn (bool $state): string => $state ? 'Да' : 'Нет'),

            ExportColumn::make('is_active')
                ->label('Активен в ЛК')
                ->formatStateUsing(fn (bool $state): string => $state ? 'Да' : 'Нет'),

            ExportColumn::make('is_elective')
                ->label('Факультатив')
                ->formatStateUsing(fn (bool $state): string => $state ? 'Да' : 'Нет'),

            ExportColumn::make('created_at')
                ->label('Создан')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),

            ExportColumn::make('updated_at')
                ->label('Обновлён')
                ->formatStateUsing(fn (mixed $state): mixed => FormulaGuard::exportState($state)),
        ]);
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Экспорт курсов завершён, обработано '.number_format($export->successful_rows).' записей.';

        if ($failed = $export->getFailedRowsCount()) {
            $body .= ' Не удалось экспортировать '.number_format($failed).' строк.';
        }

        return $body;
    }
}
