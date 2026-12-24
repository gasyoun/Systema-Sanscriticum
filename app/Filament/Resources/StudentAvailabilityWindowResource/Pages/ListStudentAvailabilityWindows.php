<?php

declare(strict_types=1);

namespace App\Filament\Resources\StudentAvailabilityWindowResource\Pages;

use App\Filament\Resources\StudentAvailabilityWindowResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListStudentAvailabilityWindows extends ListRecords
{
    protected static string $resource = StudentAvailabilityWindowResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // This list only displays the related student's name; actions resolve full records.
        return parent::paginateTableQuery($query->with('user:id,name'));
    }

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
