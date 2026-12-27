<?php

declare(strict_types=1);

namespace App\Filament\Resources\CourseMaterialResource;

use App\Filament\Resources\CourseMaterialResource;
use App\Filament\Resources\LessonResource;
use App\Models\Lesson;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

class LessonFilesOnLibraryWidget extends Widget
{
    protected static string $view = 'filament.resources.course-material-resource.lesson-files-on-library';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CourseMaterialResource::canViewAny();
    }

    /**
     * @return Collection<int, Lesson>
     */
    public function lessons(): Collection
    {
        $query = Lesson::query()
            ->withAttachments()
            ->with('course:id,title')
            ->orderByDesc('lesson_date')
            ->limit(40);

        $user = auth()->user();
        if ($user?->isTeacher()) {
            $query->whereHas('course', fn ($course) => $course->forTeacher($user->teacher_id));
        }

        return $query->get(['id', 'course_id', 'title', 'lesson_date', 'attachments']);
    }

    public function lessonEditUrl(Lesson $lesson): string
    {
        return LessonResource::getUrl('edit', ['record' => $lesson]);
    }
}
