<?php

declare(strict_types=1);

namespace App\Filament\Resources\ContentCandidateResource\Pages;

use App\Filament\Resources\ContentCandidateResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListContentCandidates extends ListRecords
{
    protected static string $resource = ContentCandidateResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Draft text and metadata are needed only when resolving an individual record.
        return parent::paginateTableQuery($query->select([
            'id', 'type', 'status', 'lesson_id', 'title', 'channel_target', 'created_at',
        ])->with('lesson:id,title'));
    }
}
