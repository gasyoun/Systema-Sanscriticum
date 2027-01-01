<?php

namespace App\Filament\Imports;

use App\Models\Course;
use App\Models\Lesson;
use App\Support\RoleGate;
use Carbon\Carbon;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Str;

class LessonImporter extends Importer
{
    protected static ?string $model = Lesson::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('course')
                ->relationship(resolveUsing: 'title')
                ->requiredMapping()
                ->label('Название курса'),

            ImportColumn::make('block_number')
                ->requiredMapping()
                ->rules(['required', 'integer', 'min:1', 'max:200'])
                ->castStateUsing(fn ($state): ?int => ($state === null || trim((string) $state) === '') ? null : (int) $state
                )
                ->label('Блок (просто цифра: 1, 2, 3 или 4)'),

            ImportColumn::make('title')
                ->requiredMapping()
                ->label('Название урока'),

            ImportColumn::make('lesson_date')
                ->requiredMapping()
                ->label('Дата урока')
                ->castStateUsing(function ($state): string {
                    $value = trim((string) $state);
                    if ($value === '') {
                        throw new RowImportFailedException('Не указана дата урока.');
                    }

                    foreach (['Y-m-d', 'Y-m-d H:i:s', 'd.m.Y', 'd/m/Y'] as $format) {
                        try {
                            $parsed = Carbon::createFromFormat('!'.$format, $value);
                        } catch (\Throwable) {
                            continue;
                        }
                        $errors = Carbon::getLastErrors();
                        if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                            return $parsed->format('Y-m-d');
                        }
                    }

                    throw new RowImportFailedException('Некорректная дата урока: ожидается ГГГГ-ММ-ДД или ДД.ММ.ГГГГ.');
                }),

            ImportColumn::make('topic')
                ->label('Описание / Тема'),

            ImportColumn::make('youtube_url')
                ->label('Ссылка YouTube'),

            ImportColumn::make('rutube_url')
                ->label('Ссылка Rutube'),
        ];
    }

    public function resolveRecord(): ?Lesson
    {
        $title = $this->data['title'] ?? 'Без названия';
        $youtube = $this->data['youtube_url'] ?? null;
        $rutube = $this->data['rutube_url'] ?? null;

        // ВАЖНО: дедуплицировать по title нельзя — в одном блоке легко встречаются
        // несколько уроков с одинаковым названием (напр. два «Кочергина 10 (проверка)»).
        // Поиск по title тихо перезаписывал бы соседний урок, и часть занятий «пропадала».
        // Сопоставляем курс по тому же title, который использует колонка импорта.
        // Одна видеозапись может использоваться в нескольких курсах: импорт
        // строки курса не должен переносить урок из другого курса.
        $courseId = Course::query()->where('title', $this->data['course'] ?? null)->value('id');
        // Без сопоставленного курса сохраняем прежний поиск существующего урока по ссылке.
        $courseScope = $courseId === null || blank($this->columnMap['course'] ?? null)
            ? []
            : ['course_id' => $courseId];

        if (! empty($youtube)) {
            $lesson = Lesson::firstOrNew($courseScope + ['youtube_url' => $youtube]);
        } elseif (! empty($rutube)) {
            $lesson = Lesson::firstOrNew($courseScope + ['rutube_url' => $rutube]);
        } else {
            // Видео нет — заголовок, блок и дата уникальны только в пределах курса.
            $attributes = [
                'title' => $title,
                'block_number' => $this->data['block_number'] ?? null,
                'lesson_date' => $this->data['lesson_date'] ?? null,
            ];
            $lesson = null;
            if ($courseId !== null && $attributes['lesson_date'] !== null) {
                $lesson = Lesson::query()
                    ->where('course_id', $courseId)
                    ->where('title', $attributes['title'])
                    ->where('block_number', $attributes['block_number'])
                    ->whereDate('lesson_date', $attributes['lesson_date'])
                    ->first();
            }
            $lesson ??= new Lesson($attributes);
        }

        if (! $this->actorMayImport($lesson)) {
            return null;
        }

        if (! $lesson->exists) {
            $lesson->slug = Str::slug($title).'-'.rand(10000, 99999);
        }

        return $lesson;
    }

    /**
     * Импорт пишет урок в курс. Учитель может трогать только свой курс:
     * и целевой курс строки, и курс уже найденного урока.
     */
    private function actorMayImport(Lesson $lesson): bool
    {
        if (RoleGate::adminOnly()) {
            return true;
        }

        $courseMapped = filled($this->columnMap['course'] ?? null);
        $targetCourseId = null;
        if ($courseMapped) {
            $targetCourseId = Course::query()->where('title', $this->data['course'] ?? null)->value('id');
            if ($targetCourseId === null || ! $this->actorMayEditCourse((int) $targetCourseId)) {
                return false;
            }
        }

        if ($lesson->exists) {
            return $this->actorMayEditCourse($lesson->course_id !== null ? (int) $lesson->course_id : null);
        }

        return $targetCourseId !== null;
    }

    private function actorMayEditCourse(?int $courseId): bool
    {
        $user = auth()->user();
        if (! $user?->isTeacher() || $user->teacher_id === null || $courseId === null) {
            return false;
        }

        $course = Course::query()->find($courseId);

        return $course !== null && $course->isTaughtBy((int) $user->teacher_id);
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Импорт уроков завершен. Успешно загружено: '.number_format($import->successful_rows).'.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' Строк с ошибками: '.number_format($failedRowsCount).'. (Скачайте файл ошибок в уведомлениях!)';
        }

        return $body;
    }
}
