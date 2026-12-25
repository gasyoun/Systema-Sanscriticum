<?php

namespace App\Filament\Resources\LessonResource\Pages;

use App\Filament\Imports\LessonImporter;
use App\Filament\Resources\LessonResource; // <--- Добавили импорт класса
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListLessons extends ListRecords
{
    protected static string $resource = LessonResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Only the list needs this projection; actions and edit resolve full records separately.
        return parent::paginateTableQuery($query->select([
            'id', 'course_id', 'group_id', 'title', 'block_number',
            'block_half', 'sort_order', 'is_free', 'show_on_main', 'transcript_file',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            // НОВАЯ КНОПКА ИМПОРТА
            Actions\ImportAction::make()
                ->importer(LessonImporter::class)
                ->label('Импорт из Excel (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('info'),

            // Старая кнопка "Создать" (оставляем её)
            Actions\CreateAction::make(),
        ];
    }
}
