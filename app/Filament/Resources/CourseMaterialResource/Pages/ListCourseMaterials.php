<?php

namespace App\Filament\Resources\CourseMaterialResource\Pages;

use App\Filament\Resources\CourseMaterialResource;
use App\Filament\Resources\CourseMaterialResource\LessonFilesOnLibraryWidget;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;

class ListCourseMaterials extends ListRecords
{
    protected static string $resource = CourseMaterialResource::class;

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        // The list needs the material's link and display metadata, not notes
        // or the full course payload. Keep course teacher_id for row policy.
        return parent::paginateTableQuery($query->select([
            'id', 'course_id', 'lesson_id', 'title', 'author', 'year', 'source_url',
            'download_url', 'host', 'kind', 'sort_order', 'is_visible',
        ])->with('course:id,title,teacher_id'));
    }

    public function getSubheading(): ?string
    {
        return 'Это библиотека ссылок на литературу. Еженедельные файлы (хинди и другие) лежат в уроках — таблица ниже.';
    }

    protected function getHeaderWidgets(): array
    {
        return [LessonFilesOnLibraryWidget::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
