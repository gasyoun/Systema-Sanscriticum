<?php

namespace App\Filament\Resources\StudentGroupResource\Pages;

use App\Filament\Resources\StudentGroupResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListStudentGroups extends ListRecords
{
    protected static string $resource = StudentGroupResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // The group list displays course titles only; the detail page uses full records.
        return parent::paginateTableQuery($query->with('courses:id,title'));
    }

    // Группы не создаются преподавателем — кнопку «Создать» не выводим.
    protected function getHeaderActions(): array
    {
        return [];
    }
}
