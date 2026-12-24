<?php

declare(strict_types=1);

namespace App\Filament\Resources\CourseResource\Pages;

use App\Filament\Exports\CourseExporter;
use App\Filament\Resources\CourseResource;
use App\Support\CourseListHeading;
use Filament\Actions;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListCourses extends ListRecords
{
    protected static string $resource = CourseResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // Keep Filament's aggregate selections (favorites_count), but omit the
        // course payload that belongs to the separately resolved edit/export
        // record. Teacher ID is still needed for the row edit permission check.
        $columns = $query->getQuery()->columns ?? ['courses.*'];
        $index = array_search('courses.*', $columns, true);
        if ($index !== false) {
            array_splice($columns, $index, 1, [
                'courses.id', 'courses.teacher_id', 'courses.title', 'courses.description',
                'courses.slug', 'courses.is_elective', 'courses.is_visible', 'courses.is_active',
                'courses.guest_visit_enabled',
            ]);
            $query->select($columns);
        }

        return parent::paginateTableQuery($query->with('groups:groups.id,groups.name'));
    }

    public function getTitle(): string
    {
        return CourseListHeading::forQuery(CourseResource::getEloquentQuery());
    }

    public function getHeading(): string
    {
        return $this->getTitle();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),

            Actions\ExportAction::make()
                ->label('Экспорт в CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->exporter(CourseExporter::class)
                ->formats([
                    ExportFormat::Csv,
                ])
                ->fileName(fn () => 'courses-'.now()->format('Y-m-d_H-i-s')),
        ];
    }
}
