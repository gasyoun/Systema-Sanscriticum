<?php

namespace App\Filament\Resources\TeacherVacationResource\Pages;

use App\Filament\Resources\TeacherVacationResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListTeacherVacations extends ListRecords
{
    protected static string $resource = TeacherVacationResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // The vacation list needs no profile details beyond the name and window.
        return parent::paginateTableQuery($query->select([
            'id', 'name', 'on_vacation_from', 'on_vacation_until',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
