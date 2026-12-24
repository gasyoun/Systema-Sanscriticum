<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Pages\LessonMaterials\LessonMaterialsStatsWidget;
use App\Filament\Resources\LessonResource;
use App\Models\Course;
use App\Models\Lesson;
use App\Services\Materials\TranscriptArchiver;
use App\Support\RoleGate;
use Filament\Pages\Page;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LessonMaterials extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Материалы уроков';

    protected static ?string $navigationGroup = 'Обучение';

    protected static ?int $navigationSort = 30;

    protected static ?string $title = 'Материалы уроков';

    protected static ?string $slug = 'lesson-materials';

    protected static string $view = 'filament.pages.lesson-materials';

    public static function canAccess(): bool
    {
        return RoleGate::isSuperAdmin();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return RoleGate::isSuperAdmin();
    }

    protected function getHeaderWidgets(): array
    {
        return [LessonMaterialsStatsWidget::class];
    }

    /**
     * Выгрузка стенограмм одним ZIP, внутри — папка на курс.
     *
     * Ссылка, а не ->action(): собирать архив в действии и редиректить на выдачу
     * нельзя — Filament оставляет после этого пустую модалку (тот же урок, что у
     * «Дизайна курсов»). Архив собирает сам маршрут и удаляет файл после отправки.
     */
    protected function getHeaderActions(): array
    {
        $available = app(TranscriptArchiver::class)->countAvailable();

        return [
            \Filament\Actions\Action::make('transcriptsZip')
                ->label('Скачать стенограммы')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->badge($available > 0 ? (string) $available : null)
                ->tooltip('ZIP со стенограммами всех курсов: внутри папка на курс, файл на урок.')
                ->url(route('lesson-materials.transcripts'))
                ->disabled($available === 0),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Lesson::query()
                ->select([
                    'id', 'course_id', 'title', 'block_number', 'lesson_date',
                    'youtube_url', 'rutube_url', 'video_url', 'attachments', 'transcript_file',
                    'homework_enabled', 'homework_prompt', 'flash_cards', 'is_published',
                ])
                ->with('course:id,title'))
            ->groups([
                Group::make('course_id')
                    ->label('Курс')
                    ->getTitleFromRecordUsing(fn (Lesson $record): string => $record->course
                        ? $record->course->title.' (№'.$record->course_id.')'
                        : 'Курс №'.$record->course_id)
                    ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query
                        ->orderBy(
                            Course::query()->select('title')->whereColumn('lessons.course_id', 'courses.id'),
                            $direction,
                        )
                        ->orderBy('lessons.course_id', $direction))
                    ->collapsible(),
            ])
            ->defaultGroup('course_id')
            ->defaultSort('lesson_date')
            ->columns([
                TextColumn::make('title')->label('Урок')->searchable()->wrap()->limit(70)
                    ->url(fn (Lesson $record): string => LessonResource::getUrl('edit', ['record' => $record]))
                    ->color('primary'),

                TextColumn::make('block_number')->label('Блок')->alignCenter()->toggleable(),

                TextColumn::make('lesson_date')->label('Дата')->date('d.m.Y')->sortable()->toggleable(),

                IconColumn::make('has_core_materials')->label('Материалы')->boolean()->alignCenter()
                    ->getStateUsing(fn (Lesson $record): bool => $record->hasCoreMaterials()),

                IconColumn::make('has_video')->label('Видео')->boolean()->alignCenter()
                    ->getStateUsing(fn (Lesson $record): bool => $record->hasVideo()),

                TextColumn::make('attachments_count')->label('Вложения')->alignCenter()->badge()
                    ->getStateUsing(fn (Lesson $record): string => $record->attachmentsCount() ? (string) $record->attachmentsCount() : '—')
                    ->color(fn (string $state): string => $state === '—' ? 'gray' : 'success')
                    ->tooltip(fn (Lesson $record): ?string => self::attachmentsTooltip($record)),

                TextColumn::make('attachment_names')->label('Файлы')->wrap()->limit(80)
                    ->getStateUsing(fn (Lesson $record): string => implode(', ', $record->attachmentBasenames()) ?: '—')
                    ->tooltip(fn (Lesson $record): ?string => ($names = $record->attachmentBasenames()) === [] ? null : implode("\n", $names)),

                IconColumn::make('has_transcript')->label('Транскрипт')->boolean()->alignCenter()
                    ->getStateUsing(fn (Lesson $record): bool => $record->hasTranscript()),

                IconColumn::make('has_homework')->label('ДЗ')->boolean()->alignCenter()->toggleable()
                    ->getStateUsing(fn (Lesson $record): bool => $record->hasHomeworkMaterial()),

                IconColumn::make('has_flashcards')->label('Флешкарты')->boolean()->alignCenter()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->getStateUsing(fn (Lesson $record): bool => $record->hasFlashcards()),
            ])
            ->filters([
                SelectFilter::make('course_id')->label('Курс')
                    ->options(fn (): array => Course::orderBy('title')->pluck('title', 'id')->all()),

                SelectFilter::make('material_type')->label('Тип материала')
                    ->options([
                        'core' => 'Есть материалы',
                        'none' => 'Без материалов',
                        'video' => 'Видео',
                        'attachments' => 'Вложения',
                        'transcript' => 'Транскрипт',
                        'homework' => 'Домашка',
                        'flashcards' => 'Флешкарты',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'core' => $query->withCoreMaterials(),
                        'none' => $query->withoutCoreMaterials(),
                        'video' => $query->withVideo(),
                        'attachments' => $query->withAttachments(),
                        'transcript' => $query->withTranscript(),
                        'homework' => $query->withHomework(),
                        'flashcards' => $query->withFlashcards(),
                        default => $query,
                    }),

                TernaryFilter::make('is_published')->label('Публикация')
                    ->placeholder('Все')->trueLabel('Опубликованные')->falseLabel('Черновики'),
            ])
            ->recordUrl(fn (Lesson $record): string => LessonResource::getUrl('edit', ['record' => $record]))
            ->actions([
                Action::make('openLesson')
                    ->label('Открыть урок')
                    ->icon('heroicon-m-arrow-top-right-on-square')
                    ->url(fn (Lesson $record): string => LessonResource::getUrl('edit', ['record' => $record])),
            ])
            ->defaultPaginationPageOption(50)
            ->paginated([25, 50, 100, 'all']);
    }

    private static function attachmentsTooltip(Lesson $lesson): ?string
    {
        $types = $lesson->attachmentTypes();
        if (empty($types)) {
            return null;
        }

        $labels = ['pdf' => 'PDF', 'audio' => 'Аудио', 'video' => 'Видео', 'archive' => 'Архив', 'doc' => 'Документы', 'other' => 'Прочее'];

        return collect($types)
            ->map(fn (int $count, string $type): string => ($labels[$type] ?? $type).': '.$count)
            ->implode(', ');
    }
}
