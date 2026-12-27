<?php

namespace App\Filament\Resources\LessonResource\Pages;

use App\Filament\Resources\LessonResource;
use App\Models\Lesson;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditLesson extends EditRecord
{
    protected static string $resource = LessonResource::class;

    protected function beforeValidate(): void
    {
        $record = $this->getRecord();

        LessonResource::assertOwnedStoredFiles($record instanceof Lesson ? $record : null, $this->data);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('downloadTranscript')
                ->label('Скачать стенограмму')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->visible(fn (): bool => $this->record->hasTranscript())
                ->url(fn (): string => route('admin.lesson.transcript', $this->record))
                ->openUrlInNewTab(),
            Actions\DeleteAction::make(),
        ];
    }
}
