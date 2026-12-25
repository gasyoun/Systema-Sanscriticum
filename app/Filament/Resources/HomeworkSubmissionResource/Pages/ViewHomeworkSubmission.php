<?php

namespace App\Filament\Resources\HomeworkSubmissionResource\Pages;

use App\Filament\Resources\HomeworkSubmissionResource;
use App\Models\HomeworkSubmission;
use App\Models\Lesson;
use App\Services\HomeworkImagePdfService;
use App\Services\HomeworkService;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ViewHomeworkSubmission extends ViewRecord
{
    protected static string $resource = HomeworkSubmissionResource::class;

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Работа')
                ->columns(3)
                ->schema([
                    TextEntry::make('user.name')->label('Студент'),
                    TextEntry::make('course.title')->label('Курс'),
                    TextEntry::make('lesson.title')->label('Урок'),
                    TextEntry::make('status')
                        ->label('Статус')
                        ->badge()
                        ->formatStateUsing(fn (string $state): string => match ($state) {
                            HomeworkSubmission::STATUS_SUBMITTED => 'На проверке',
                            HomeworkSubmission::STATUS_NEEDS_REVISION => 'На доработку',
                            HomeworkSubmission::STATUS_ACCEPTED => 'Принято',
                            default => $state,
                        })
                        ->color(fn (string $state): string => match ($state) {
                            HomeworkSubmission::STATUS_SUBMITTED => 'info',
                            HomeworkSubmission::STATUS_NEEDS_REVISION => 'danger',
                            HomeworkSubmission::STATUS_ACCEPTED => 'success',
                            default => 'gray',
                        }),
                ]),

            Section::make('Переписка и файлы')
                ->schema([
                    ViewEntry::make('thread')
                        ->view('filament.homework.thread'),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadImagesPdf')
                ->label('Скачать PDF картинок')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                // PDF уже встроен в тред; кнопка — только принудительное скачивание.
                ->url(fn (): string => route('homework.submission.images-pdf', [
                    'submission' => $this->getRecord(),
                    'download' => 1,
                ]))
                ->openUrlInNewTab()
                ->visible(function (): bool {
                    if (! HomeworkSubmissionResource::canReview($this->getRecord())) {
                        return false;
                    }

                    return app(HomeworkImagePdfService::class)
                        ->studentImageFiles($this->getRecord())
                        ->isNotEmpty();
                }),

            Action::make('accept')
                ->label('Принять')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => HomeworkSubmissionResource::canReview($this->getRecord()))
                ->form([
                    ...HomeworkSubmissionResource::reviewCommentFields(
                        HomeworkSubmission::STATUS_ACCEPTED,
                        bodyRequired: false,
                        draftKey: HomeworkSubmissionResource::reviewDraftKey($this->getRecord(), HomeworkSubmission::STATUS_ACCEPTED),
                    ),
                    $this->feedbackFilesField(),
                ])
                ->action(fn (array $data) => $this->review(HomeworkSubmission::STATUS_ACCEPTED, $data)),

            Action::make('return')
                ->label('Вернуть на доработку')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('danger')
                ->visible(fn (): bool => HomeworkSubmissionResource::canReview($this->getRecord()))
                ->form([
                    ...HomeworkSubmissionResource::reviewCommentFields(
                        HomeworkSubmission::STATUS_NEEDS_REVISION,
                        bodyRequired: true,
                        draftKey: HomeworkSubmissionResource::reviewDraftKey($this->getRecord(), HomeworkSubmission::STATUS_NEEDS_REVISION),
                    ),
                    $this->feedbackFilesField(),
                ])
                ->action(fn (array $data) => $this->review(HomeworkSubmission::STATUS_NEEDS_REVISION, $data)),

            // H2120: ошибочно залитое ДЗ (не тот урок / не тот файл) —
            // стереть студенческие вложения и открыть приём на правку.
            Action::make('clearStudentFiles')
                ->label('Стереть файлы студента')
                ->icon('heroicon-o-trash')
                ->color('gray')
                ->visible(fn (): bool => HomeworkSubmissionResource::canReview($this->getRecord()))
                ->requiresConfirmation()
                ->modalHeading('Стереть залитые файлы студента?')
                ->modalDescription('Удалятся все вложения студента (с диска). Работа перейдёт в «На доработку», чтобы студент мог прикрепить файлы заново. Файлы и комментарии проверяющего сохранятся.')
                ->modalSubmitActionLabel('Стереть')
                ->action(function (): void {
                    $deleted = app(HomeworkService::class)->clearStudentFiles(
                        $this->getRecord(),
                        auth()->user(),
                        reopenForRevision: true,
                    );

                    Notification::make()
                        ->success()
                        ->title($deleted > 0
                            ? "Удалено файлов: {$deleted}. Работа открыта на доработку."
                            : 'Файлов студента не было. Работа открыта на доработку.')
                        ->send();

                    $this->redirect(HomeworkSubmissionResource::getUrl('view', ['record' => $this->getRecord()]));
                }),

            // H2142: перенести все студенческие файлы в другой урок (не туда залито).
            Action::make('moveStudentFiles')
                ->label('Перенести файлы в другой урок')
                ->icon('heroicon-o-arrow-right-circle')
                ->color('gray')
                ->visible(fn (): bool => HomeworkSubmissionResource::canReview($this->getRecord()))
                ->form([
                    Select::make('lesson_id')
                        ->label('Целевой урок (тот же курс)')
                        ->options(function (): array {
                            $record = $this->getRecord();

                            return Lesson::query()
                                ->where('course_id', $record->course_id)
                                ->where('homework_enabled', true)
                                ->where('id', '!=', $record->lesson_id)
                                ->orderBy('id')
                                ->pluck('title', 'id')
                                ->all();
                        })
                        ->required()
                        ->searchable(),
                ])
                ->modalHeading('Перенести файлы студента в другой урок?')
                ->modalDescription('Файлы останутся на диске, но привяжутся к ДЗ выбранного урока. В обоих тредах появятся служебные отметки.')
                ->modalSubmitActionLabel('Перенести')
                ->action(function (array $data): void {
                    $target = Lesson::findOrFail($data['lesson_id']);
                    $moved = app(HomeworkService::class)->moveAllStudentFiles(
                        $this->getRecord(),
                        $target,
                        auth()->user(),
                    );

                    Notification::make()
                        ->success()
                        ->title($moved > 0
                            ? "Перенесено файлов: {$moved} → «{$target->title}»."
                            : 'Студенческих файлов не было.')
                        ->send();

                    $this->redirect(HomeworkSubmissionResource::getUrl('view', ['record' => $this->getRecord()]));
                }),
        ];
    }

    private function feedbackFilesField(): FileUpload
    {
        return FileUpload::make('feedback_files')
            ->label('Файлы с правками (необязательно)')
            ->multiple()
            ->disk('local')
            ->directory('homework/feedback/'.$this->getRecord()->id)
            // Separate every upload, including same-named files in one review,
            // while keeping the original basename for the student's download.
            ->getUploadedFileNameForStorageUsing(
                static fn (TemporaryUploadedFile $file): string => Str::uuid().'/'.basename(str_replace('\\', '/', $file->getClientOriginalName())),
            )
            // Порог проверяющего свой (40 МБ): он кладёт разбор ПОВЕРХ работы.
            // Пустой ключ — откат к студенческому порогу, а не к нулю.
            ->maxSize((int) (config('homework.feedback_max_file_kb') ?: config('homework.max_file_kb', 30720)))
            ->maxFiles((int) config('homework.max_files', 10));
    }

    private function review(string $status, array $data): void
    {
        $files = [];
        $feedbackPrefix = 'homework/feedback/'.$this->getRecord()->id.'/';
        foreach (($data['feedback_files'] ?? []) as $path) {
            // FileUpload отдаёт уже сохранённый путь строкой. Чужая строка
            // не должна прикрепить файл другого студента или файл вне каталога правок.
            if (! is_string($path)
                || str_contains($path, '..')
                || str_contains($path, '\\')
                || ! str_starts_with($path, $feedbackPrefix)
                || ! Storage::disk('local')->exists($path)) {
                continue;
            }
            $files[] = [
                'disk' => 'local',
                'path' => $path,
                'original_name' => basename($path),
                'size' => Storage::disk('local')->size($path),
                'mime' => Storage::disk('local')->mimeType($path),
            ];
        }

        app(HomeworkService::class)->recordReview(
            $this->getRecord(),
            auth()->user(),
            $status,
            $data['body'] ?? null,
            $files,
        );

        Notification::make()
            ->success()
            ->title($status === HomeworkSubmission::STATUS_ACCEPTED ? 'Работа принята' : 'Возвращено на доработку')
            ->send();

        $this->redirect(HomeworkSubmissionResource::getUrl('view', ['record' => $this->getRecord()]));
    }
}
