<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\SrsDeckResource\Pages;
use App\Filament\Resources\SrsDeckResource\RelationManagers;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\SrsDeck;
use App\Models\SrsNoteType;
use App\Support\RoleGate;
use App\Support\Roles;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Teacher + admin CRUD for SRS decks (Wave 2, H1487; H2049 opens to teachers).
 * Behind config('srs.enabled') — same flag pattern as MessageTemplateResource.
 */
class SrsDeckResource extends Resource
{
    protected static ?string $model = SrsDeck::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationGroup = 'Допматериалы';

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'SRS — колоды';

    protected static ?string $modelLabel = 'колода SRS';

    protected static ?string $pluralModelLabel = 'SRS — колоды';

    /**
     * Staff who may author SRS content (system decks + cards).
     */
    public static function canAuthor(): bool
    {
        return (bool) config('srs.enabled')
            && RoleGate::any(Roles::ADMIN, Roles::TEACHER);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAuthor();
    }

    public static function canViewAny(): bool
    {
        return self::canAuthor();
    }

    public static function canCreate(): bool
    {
        return self::canAuthor();
    }

    public static function canEdit($record): bool
    {
        return self::canAuthor() && self::authorMayAccessDeck($record);
    }

    public static function canDelete($record): bool
    {
        return self::canEdit($record);
    }

    public static function canDeleteAny(): bool
    {
        return self::canAuthor();
    }

    /**
     * Преподаватель правит каталог system/public и флешкарты своих уроков.
     * Личная колода студента (visibility=private и свой user_id) в этот список
     * не входит: кабинет отдаёт её только владельцу.
     */
    public static function constrainAuthoringQuery(Builder $query): Builder
    {
        $user = auth()->user();
        if ($user === null || $user->isAdminLike() || (bool) $user->is_admin) {
            return $query;
        }

        if (! $user->isTeacher()) {
            return $query->whereRaw('1 = 0');
        }

        $teacherId = $user->teacher_id;

        return $query->where(function (Builder $scope) use ($user, $teacherId): void {
            $scope->whereIn('visibility', ['system', 'public'])
                ->orWhere('user_id', $user->id)
                ->orWhere(function (Builder $unowned) use ($teacherId): void {
                    $unowned->where('visibility', 'private')
                        ->whereNull('user_id')
                        ->where(function (Builder $lessonScope) use ($teacherId): void {
                            $lessonScope->whereNull('lesson_id')
                                ->orWhereHas(
                                    'lesson.course',
                                    fn (Builder $course) => $course->forTeacher($teacherId),
                                );
                        });
                });
        });
    }

    public static function authorMayAccessDeck(mixed $record): bool
    {
        if (! $record instanceof SrsDeck) {
            return $record === null;
        }

        $user = auth()->user();
        if ($user === null) {
            return false;
        }
        if ($user->isAdminLike() || (bool) $user->is_admin) {
            return true;
        }
        if (! $user->isTeacher()) {
            return false;
        }

        if (in_array($record->visibility, ['system', 'public'], true)) {
            return true;
        }
        if ((int) $record->user_id === (int) $user->id) {
            return true;
        }
        if ($record->visibility !== 'private' || $record->user_id !== null) {
            return false;
        }
        if ($record->lesson_id === null) {
            return true;
        }

        $record->loadMissing('lesson.course');

        return $record->lesson?->course?->isTaughtBy($user->teacher_id) === true;
    }

    public static function getEloquentQuery(): Builder
    {
        return self::constrainAuthoringQuery(parent::getEloquentQuery());
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Колода')->schema([
                Forms\Components\TextInput::make('name')
                    ->label('Название')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Forms\Set $set, ?string $state, ?string $old, Get $get, string $operation): void {
                        // Renaming an existing deck must not change its shared URL.
                        if ($operation !== 'create') {
                            return;
                        }

                        if (blank($get('slug')) || $get('slug') === Str::slug((string) $old)) {
                            $set('slug', Str::slug((string) $state));
                        }
                    }),

                Forms\Components\TextInput::make('slug')
                    ->label('Slug (URL)')
                    ->maxLength(255)
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->rules(['alpha_dash', 'not_in:stats,decks'])
                    ->helperText('Сегмент URL: /koloda/{slug} и /dvaram/koloda/{slug}. Латиница, цифры, дефис. Нельзя stats/decks.'),

                Forms\Components\Select::make('note_type_id')
                    ->label('Тип карточки')
                    ->relationship('noteType', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->createOptionForm([
                        Forms\Components\TextInput::make('key')->label('Ключ')->required()->maxLength(64),
                        Forms\Components\TextInput::make('name')->label('Название')->required()->maxLength(255),
                        Forms\Components\Select::make('language')
                            ->label('Язык')
                            ->options(['sa' => 'Санскрит', 'hi' => 'Хинди'])
                            ->default('sa')
                            ->required(),
                        Forms\Components\TagsInput::make('fields')
                            ->label('Поля')
                            ->placeholder('devanagari, iast, …')
                            ->default(['devanagari', 'iast', 'cyrillic', 'translation'])
                            ->required(),
                    ])
                    ->createOptionUsing(function (array $data): int {
                        return SrsNoteType::create($data)->id;
                    }),

                Forms\Components\Select::make('language')
                    ->label('Язык')
                    ->options(['sa' => 'Санскрит', 'hi' => 'Хинди'])
                    ->default('sa')
                    ->required()
                    ->native(false),

                Forms\Components\Select::make('visibility')
                    ->label('Видимость')
                    ->options([
                        'system' => 'Системная',
                        'public' => 'Публичная',
                        'private' => 'Приватная',
                    ])
                    ->default('public')
                    ->required()
                    ->native(false)
                    ->helperText('system/public — видны студентам; private — только владельцу. Колода урока всегда приватная.')
                    ->rule(fn (Get $get, ?Model $record) => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                        $lessonId = $get('lesson_id') ?: ($record instanceof SrsDeck ? $record->lesson_id : null);
                        if ($lessonId && $value !== 'private') {
                            $fail('Флешкарты урока остаются приватными и не открываются на /koloda.');
                        }

                        if ($record instanceof SrsDeck
                            && $record->lesson_id
                            && $record->visibility === 'private'
                            && $value !== 'private') {
                            $fail('Флешкарты урока остаются приватными и не открываются на /koloda.');
                        }
                    }),

                Forms\Components\Select::make('user_id')
                    ->label('Владелец')
                    ->relationship(
                        name: 'owner',
                        titleAttribute: 'name',
                        modifyQueryUsing: function (Builder $query): void {
                            $user = auth()->user();
                            // Преподаватель не выбирает чужого владельца: иначе
                            // в списке оказываются имена студентов.
                            if ($user?->isTeacher() && ! $user->isAdminLike()) {
                                $query->whereKey($user->id);
                            }
                        },
                    )
                    ->searchable()
                    ->preload()
                    ->nullable()
                    // Relationship-Select проверяет только exists. Учитель иначе
                    // сохраняет приватную колоду на чужого студента.
                    ->rule(fn () => function (string $attribute, $value, \Closure $fail): void {
                        if ($value === null || $value === '') {
                            return;
                        }

                        $user = auth()->user();
                        if ($user?->isTeacher()
                            && ! $user->isAdminLike()
                            && (int) $value !== (int) $user->id) {
                            $fail('Владельцем колоды можно указать только себя.');
                        }
                    })
                    ->helperText('NULL = системная колода без личного владельца.'),

                Forms\Components\Textarea::make('description')
                    ->label('Описание')
                    ->rows(3)
                    ->columnSpanFull(),
            ])->columns(2),

            Forms\Components\Section::make('Таксономия (H7966)')->schema([
                Forms\Components\Select::make('topic')
                    ->label('Тема')
                    ->options(SrsDeck::TOPICS)
                    ->placeholder('— не задана —')
                    ->native(false)
                    ->helperText('Заполняется офлайн-проходом, учитель утверждает до публикации (Q9).'),

                Forms\Components\Select::make('difficulty')
                    ->label('Сложность')
                    ->options(SrsDeck::DIFFICULTIES)
                    ->placeholder('— не задана —')
                    ->native(false),

                Forms\Components\Select::make('size_tier')
                    ->label('Размер')
                    ->options(SrsDeck::SIZE_TIERS)
                    ->placeholder('— считается по числу карточек —')
                    ->native(false)
                    ->helperText('Пересчитывается сидерами SrsTaxonomySeeder / SrsMegaDeckSegmentationSeeder.'),

                Forms\Components\TagsInput::make('tags')
                    ->label('Теги')
                    ->placeholder('band:top500, …')
                    ->helperText('Свободные метки (json), например band:top500 у сегментов мега-деков.'),
            ])->columns(2),

            Forms\Components\Section::make('Привязка к курсу / уроку')->schema([
                Forms\Components\Select::make('course_id')
                    ->label('Курс')
                    ->relationship(
                        name: 'course',
                        titleAttribute: 'title',
                        modifyQueryUsing: function (Builder $query): void {
                            $user = auth()->user();
                            if ($user && $user->isTeacher()) {
                                $query->forTeacher($user->teacher_id);
                            }
                        },
                    )
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->live()
                    ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                        if ($value === null || $value === '') {
                            return;
                        }

                        Course::teacherCourseValidationRule()($attribute, $value, $fail);
                    }),

                Forms\Components\Select::make('lesson_id')
                    ->label('Урок')
                    ->relationship(
                        'lesson',
                        'title',
                        function (Get $get, Builder $query): void {
                            if ($get('course_id')) {
                                $query->where('course_id', $get('course_id'));
                            }

                            $user = auth()->user();
                            if ($user && $user->isTeacher()) {
                                $query->whereHas('course', fn (Builder $course) => $course->forTeacher($user->teacher_id));
                            }
                        },
                    )
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->required(fn (?Model $record): bool => $record instanceof SrsDeck && filled($record->lesson_id))
                    ->validationMessages([
                        'required' => 'Колода урока остаётся на своём уроке.',
                    ])
                    ->rule(fn (Get $get, ?Model $record) => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                        if ($record instanceof SrsDeck && $record->lesson_id) {
                            if ((int) $value !== (int) $record->lesson_id) {
                                $fail('Колода урока остаётся на своём уроке.');
                            }

                            return;
                        }

                        if ($value === null || $value === '') {
                            return;
                        }

                        $lesson = Lesson::query()->with('course')->find($value);
                        if (! $lesson instanceof Lesson) {
                            $fail('Такого урока нет.');

                            return;
                        }

                        $courseId = $get('course_id');
                        if ($courseId && (int) $lesson->course_id !== (int) $courseId) {
                            $fail('Урок относится к другому курсу.');

                            return;
                        }

                        $user = auth()->user();
                        if ($user?->isTeacher() && ! $lesson->course?->isTaughtBy($user->teacher_id)) {
                            $fail('Этот урок не из вашего курса.');

                            return;
                        }

                        $taken = SrsDeck::query()
                            ->where('lesson_id', $lesson->id)
                            ->when($record instanceof SrsDeck, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
                            ->exists();
                        if ($taken) {
                            $fail('У этого урока уже есть колода флешкарт.');
                        }
                    }),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['noteType:id,name', 'course:id,title', 'lesson:id,title']))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Название')
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                Tables\Columns\TextColumn::make('slug')
                    ->label('Slug')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable(),

                Tables\Columns\TextColumn::make('language')
                    ->label('Язык')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'hi' ? 'Хинди' : 'Санскрит'),

                Tables\Columns\TextColumn::make('visibility')
                    ->label('Видимость')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'system' => 'info',
                        'public' => 'success',
                        'private' => 'gray',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('topic')
                    ->label('Тема')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => SrsDeck::TOPICS[$state] ?? (string) $state)
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('difficulty')
                    ->label('Сложность')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => SrsDeck::DIFFICULTIES[$state] ?? (string) $state)
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('size_tier')
                    ->label('Размер')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => SrsDeck::SIZE_TIERS[$state] ?? (string) $state)
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('noteType.name')
                    ->label('Тип')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('course.title')
                    ->label('Курс')
                    ->toggleable()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('lesson.title')
                    ->label('Урок')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('cards_count')
                    ->counts('cards')
                    ->label('Карт')
                    ->sortable(),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Обновлена')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('topic')
                    ->label('Тема')
                    ->options(SrsDeck::TOPICS),
                Tables\Filters\SelectFilter::make('difficulty')
                    ->label('Сложность')
                    ->options(SrsDeck::DIFFICULTIES),
                Tables\Filters\SelectFilter::make('size_tier')
                    ->label('Размер')
                    ->options(SrsDeck::SIZE_TIERS),
                Tables\Filters\SelectFilter::make('language')
                    ->label('Язык')
                    ->options(['sa' => 'Санскрит', 'hi' => 'Хинди']),
                Tables\Filters\SelectFilter::make('visibility')
                    ->label('Видимость')
                    ->options([
                        'system' => 'Системная',
                        'public' => 'Публичная',
                        'private' => 'Приватная',
                    ]),
                Tables\Filters\SelectFilter::make('course_id')
                    ->label('Курс')
                    ->relationship('course', 'title')
                    ->searchable()
                    ->preload(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\CardsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSrsDecks::route('/'),
            'create' => Pages\CreateSrsDeck::route('/create'),
            'edit' => Pages\EditSrsDeck::route('/{record}/edit'),
        ];
    }
}
