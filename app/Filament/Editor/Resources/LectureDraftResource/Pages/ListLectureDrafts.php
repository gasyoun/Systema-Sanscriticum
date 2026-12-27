<?php

declare(strict_types=1);

namespace App\Filament\Editor\Resources\LectureDraftResource\Pages;

use App\Filament\Editor\Resources\LectureDraftResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListLectureDrafts extends ListRecords
{
    protected static string $resource = LectureDraftResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // List rows do not need editor metadata, working paths, or diagnostic logs.
        return parent::paginateTableQuery($query->select([
            'id',
            'title',
            'status',
            'course_id',
            'lesson_id',
            'created_by',
            'updated_at',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Новая лекция')
                ->icon('heroicon-o-plus'),
        ];
    }
}
