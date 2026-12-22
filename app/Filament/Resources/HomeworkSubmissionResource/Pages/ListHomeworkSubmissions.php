<?php

namespace App\Filament\Resources\HomeworkSubmissionResource\Pages;

use App\Filament\Resources\HomeworkSubmissionResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListHomeworkSubmissions extends ListRecords
{
    protected static string $resource = HomeworkSubmissionResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // The review queue displays names/titles; actions resolve full records.
        // Keep teacher_id and group_id for the existing per-row review policy.
        return parent::paginateTableQuery($query->with([
            'user:id,name', 'course:id,title,teacher_id', 'lesson:id,title,group_id',
        ]));
    }
}
