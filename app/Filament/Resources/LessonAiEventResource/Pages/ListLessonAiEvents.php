<?php

declare(strict_types=1);

namespace App\Filament\Resources\LessonAiEventResource\Pages;

use App\Filament\Resources\LessonAiEventResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListLessonAiEvents extends ListRecords
{
    protected static string $resource = LessonAiEventResource::class;

    protected static ?string $title = 'Запросы к ИИ-помощнику занятия';

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Full selections and answers belong to the separately resolved review record.
        return parent::paginateTableQuery($query->select([
            'id',
            'created_at',
            'user_id',
            'lesson_id',
            'task',
            'status',
            'source',
            'error_code',
            'latency_ms',
            'notes_chars',
            'question',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getHeaderWidgets(): array
    {
        return [];
    }
}
