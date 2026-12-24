<?php

declare(strict_types=1);

namespace App\Filament\Resources\SrsDeckResource\Pages;

use App\Filament\Resources\SrsDeckResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListSrsDecks extends ListRecords
{
    protected static string $resource = SrsDeckResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Descriptions and tag JSON are only needed on the full edit record.
        // Keep all list metadata and Filament's cards_count selection.
        $columns = $query->getQuery()->columns ?? ['srs_decks.*'];
        $index = array_search('srs_decks.*', $columns, true);
        if ($index !== false) {
            array_splice($columns, $index, 1, [
                'srs_decks.id', 'srs_decks.user_id', 'srs_decks.course_id', 'srs_decks.lesson_id',
                'srs_decks.note_type_id', 'srs_decks.name', 'srs_decks.slug', 'srs_decks.language',
                'srs_decks.visibility', 'srs_decks.topic', 'srs_decks.difficulty', 'srs_decks.size_tier',
                'srs_decks.parent_deck_id', 'srs_decks.created_at', 'srs_decks.updated_at',
            ]);
            $query->select($columns);
        }

        return parent::paginateTableQuery($query);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Новая колода'),
        ];
    }
}
