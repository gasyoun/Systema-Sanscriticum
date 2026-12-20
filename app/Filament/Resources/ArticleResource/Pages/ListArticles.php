<?php

namespace App\Filament\Resources\ArticleResource\Pages;

use App\Filament\Resources\ArticleResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListArticles extends ListRecords
{
    protected static string $resource = ArticleResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Only the list needs a narrow projection; actions and edit screens still resolve full records.
        return parent::paginateTableQuery($query->select([
            'id',
            'category_id',
            'slug',
            'title',
            'subtitle',
            'cover_path',
            'reading_time',
            'is_published',
            'published_at',
            'views_count',
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
