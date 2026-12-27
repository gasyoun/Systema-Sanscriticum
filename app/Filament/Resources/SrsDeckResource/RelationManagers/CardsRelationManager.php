<?php

declare(strict_types=1);

namespace App\Filament\Resources\SrsDeckResource\RelationManagers;

use App\Models\SrsCard;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Arr;

class CardsRelationManager extends RelationManager
{
    protected static string $relationship = 'cards';

    protected static ?string $title = 'Карточки';

    protected static ?string $modelLabel = 'карточка';

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('fields.devanagari')
                ->label('Деванагари')
                ->maxLength(255),
            Forms\Components\TextInput::make('fields.iast')
                ->label('IAST')
                ->maxLength(255),
            Forms\Components\TextInput::make('fields.cyrillic')
                ->label('Кириллица')
                ->maxLength(255),
            Forms\Components\Textarea::make('fields.translation')
                ->label('Перевод')
                ->required()
                ->rows(2)
                ->columnSpanFull(),
            Forms\Components\Select::make('direction')
                ->label('Направление')
                ->options([
                    'front_back' => 'Скрипт → перевод',
                    'back_front' => 'Перевод → скрипт',
                ])
                ->default('front_back')
                ->required()
                ->native(false),
            Forms\Components\Select::make('source_word_id')
                ->label('Слово словаря')
                ->relationship('sourceWord', 'iast')
                ->searchable()
                ->nullable()
                ->helperText('Опциональная ссылка на DictionaryWord.'),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->columns([
                Tables\Columns\TextColumn::make('fields.devanagari')
                    ->label('Деванагари')
                    ->extraAttributes(fn (): array => $this->scriptLanguageAttributes('Deva'))
                    ->searchable(query: function ($query, string $search) {
                        return $query->where('fields->devanagari', 'like', "%{$search}%");
                    }),
                Tables\Columns\TextColumn::make('fields.iast')
                    ->label('IAST')
                    ->extraAttributes(fn (): array => $this->scriptLanguageAttributes('Latn'))
                    ->searchable(query: function ($query, string $search) {
                        return $query->where('fields->iast', 'like', "%{$search}%");
                    }),
                Tables\Columns\TextColumn::make('fields.translation')
                    ->label('Перевод')
                    ->wrap()
                    ->limit(60),
                Tables\Columns\TextColumn::make('direction')
                    ->label('Напр.')
                    ->badge(),
            ])
            ->emptyStateHeading(fn (): string => $this->hasTableSearch()
                ? 'Карточки по запросу не найдены'
                : 'В этой колоде пока нет карточек')
            ->emptyStateDescription(fn (): string => $this->hasTableSearch()
                ? 'Попробуйте другое написание на деванагари или в IAST либо очистите поиск.'
                : 'Нажмите «Добавить карточку», чтобы создать первую карточку.')
            ->headerActions([
                Tables\Actions\CreateAction::make()->label('Добавить карточку'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->mutateFormDataUsing(function (array $data, SrsCard $record): array {
                        // Imported media and alternate answers are not fields of this form.
                        $editable = Arr::only($data['fields'] ?? [], ['devanagari', 'iast', 'cyrillic', 'translation']);
                        $data['fields'] = array_replace($record->fields ?? [], $editable);

                        return $data;
                    }),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** @return array<string, string> */
    private function scriptLanguageAttributes(string $script): array
    {
        $language = $this->getOwnerRecord()->getAttribute('language');

        return match ($language) {
            'sa', 'hi' => ['lang' => $language.'-'.$script],
            default => [],
        };
    }
}
