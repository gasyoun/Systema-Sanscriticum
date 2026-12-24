<?php

namespace App\Filament\Resources\LandingPageResource\Pages;

use App\Filament\Resources\LandingPageResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListLandingPages extends ListRecords
{
    protected static string $resource = LandingPageResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Builder content belongs to the separately resolved edit/replicate record.
        return parent::paginateTableQuery($query->select([
            'id', 'title', 'slug', 'is_active', 'is_listed', 'webinar_url', 'webinar_recording_url',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
