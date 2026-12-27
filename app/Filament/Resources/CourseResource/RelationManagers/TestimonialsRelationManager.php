<?php

namespace App\Filament\Resources\CourseResource\RelationManagers;

use App\Models\Testimonial;
use App\Support\RoleGate;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class TestimonialsRelationManager extends RelationManager
{
    protected static string $relationship = 'testimonials';

    protected static ?string $title = 'Отзывы на курсе';

    protected static ?string $recordTitleAttribute = 'author_name';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query): void {
                // Преподаватель видит только уже опубликованные отзывы.
                // Очередь модерации и скрытые отзывы остаются у администратора.
                if (! RoleGate::adminOnly()) {
                    $query->where('testimonials.is_visible', true)
                        ->where('testimonials.moderation_status', Testimonial::STATUS_APPROVED);
                }
            })
            ->defaultSort('course_testimonial.sort_order')
            ->columns([
                Tables\Columns\TextColumn::make('author_name')
                    ->label('Автор')
                    ->searchable(),

                Tables\Columns\TextColumn::make('body')
                    ->label('Текст')
                    ->formatStateUsing(fn ($state) => Str::limit(strip_tags((string) $state), 60))
                    ->wrap(),

                Tables\Columns\TextColumn::make('pivot.sort_order')
                    ->label('Порядок')
                    ->badge()
                    ->color('gray'),

                Tables\Columns\IconColumn::make('is_visible')
                    ->label('Виден')
                    ->boolean(),
            ])
            ->headerActions([
                // Прикрепляем отзыв из общей библиотеки + задаём порядок показа.
                Tables\Actions\AttachAction::make()
                    ->label('Прикрепить отзыв')
                    ->preloadRecordSelect()
                    ->recordSelectSearchColumns(['author_name', 'body'])
                    ->recordSelectOptionsQuery(function (Builder $query): Builder {
                        // Неодобренный отзыв студента не попадает в выбор, даже поиском по тексту.
                        $query->where('testimonials.moderation_status', Testimonial::STATUS_APPROVED);
                        if (! RoleGate::adminOnly()) {
                            $query->where('testimonials.is_visible', true);
                        }

                        return $query;
                    })
                    ->form(fn (Tables\Actions\AttachAction $action): array => [
                        $action->getRecordSelect()
                            ->label('Отзыв из библиотеки'),
                        Forms\Components\TextInput::make('sort_order')
                            ->label('Порядок показа')
                            ->numeric()
                            ->default(0),
                    ]),
            ])
            ->actions([
                // Правка порядка показа в пивоте.
                Tables\Actions\EditAction::make()
                    ->label('Порядок')
                    ->form([
                        Forms\Components\TextInput::make('sort_order')
                            ->label('Порядок показа')
                            ->numeric()
                            ->default(0),
                    ]),
                Tables\Actions\DetachAction::make()->label('Открепить'),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DetachBulkAction::make(),
                ]),
            ]);
    }
}
