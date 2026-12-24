<?php

namespace App\Filament\Resources\ShopCourseResource\Pages;

use App\Filament\Resources\ShopCourseResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListShopCourses extends ListRecords
{
    protected static string $resource = ShopCourseResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Keep the paginator narrow; edit and action record resolution uses the full query.
        return parent::paginateTableQuery($query->select([
            'id', 'title', 'slug', 'description', 'lessons_count', 'hours_count', 'is_visible',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
