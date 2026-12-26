<?php

declare(strict_types=1);

namespace App\Filament\Imports;

use App\Filament\Resources\SrsDeckResource;
use App\Models\SrsCard;
use App\Models\SrsDeck;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;

/**
 * CSV bulk-add for SrsCard (Wave 2, H1487). Field columns are folded into the
 * JSON `fields` snapshot via fillRecordUsing (they are not real DB columns).
 */
class SrsCardImporter extends Importer
{
    protected static ?string $model = SrsCard::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('deck_id')
                ->requiredMapping()
                ->numeric()
                ->rules(['required', 'integer', 'exists:srs_decks,id'])
                ->label('ID колоды'),

            ImportColumn::make('devanagari')
                ->label('Деванагари')
                ->fillRecordUsing(function (SrsCard $record, mixed $state): void {
                    $fields = is_array($record->fields) ? $record->fields : [];
                    $fields['devanagari'] = (string) ($state ?? '');
                    $record->fields = $fields;
                }),

            ImportColumn::make('iast')
                ->label('IAST')
                ->fillRecordUsing(function (SrsCard $record, mixed $state): void {
                    $fields = is_array($record->fields) ? $record->fields : [];
                    $fields['iast'] = (string) ($state ?? '');
                    $record->fields = $fields;
                }),

            ImportColumn::make('cyrillic')
                ->label('Кириллица')
                ->fillRecordUsing(function (SrsCard $record, mixed $state): void {
                    $fields = is_array($record->fields) ? $record->fields : [];
                    $fields['cyrillic'] = (string) ($state ?? '');
                    $record->fields = $fields;
                }),

            ImportColumn::make('translation')
                ->requiredMapping()
                ->rules(['required', 'string'])
                ->label('Перевод')
                ->fillRecordUsing(function (SrsCard $record, mixed $state): void {
                    $fields = is_array($record->fields) ? $record->fields : [];
                    $fields['translation'] = (string) ($state ?? '');
                    $record->fields = $fields;
                }),

            ImportColumn::make('direction')
                ->guess(['Направление'])
                ->ignoreBlankState()
                ->label('Направление (front_back|back_front)')
                ->rules(['nullable', 'in:front_back,back_front']),

            ImportColumn::make('source_word_id')
                ->numeric()
                ->rules(['nullable', 'integer', 'exists:dictionary_words,id'])
                ->label('ID слова словаря'),

            ImportColumn::make('alt_answers_json')
                ->label('Варианты ответа (JSON)')
                ->ignoreBlankState()
                ->rules(['nullable', 'json'])
                ->fillRecordUsing(function (SrsCard $record, mixed $state): void {
                    $answers = json_decode($state, false, 512, JSON_THROW_ON_ERROR);
                    if (! is_string($answers) && (! is_array($answers) || array_filter($answers, 'is_string') !== $answers)) {
                        throw new RowImportFailedException('Укажите строку или список строк в формате JSON.');
                    }
                    $record->fields = [...$record->fields, 'alt_answers' => $answers];
                }),
        ];
    }

    public function resolveRecord(): ?SrsCard
    {
        // Filament counts a null record as a successful import row.
        if (! $this->actorMayWriteDeck((int) ($this->data['deck_id'] ?? 0))) {
            throw new RowImportFailedException('Импорт в эту колоду недоступен.');
        }

        $card = new SrsCard;
        $card->fields = [
            'devanagari' => '',
            'iast' => '',
            'cyrillic' => '',
            'translation' => '',
        ];
        $card->direction = 'front_back';

        return $card;
    }

    /**
     * Импорт пишет карточку в колоду. Личная колода студента закрыта
     * для преподавателя: кабинет уже отдаёт её только владельцу.
     */
    private function actorMayWriteDeck(int $deckId): bool
    {
        if ($deckId < 1 || ! SrsDeckResource::canAuthor()) {
            return false;
        }

        $user = auth()->user();
        if ($user?->isAdminLike() || $user?->is_admin) {
            return true;
        }

        $deck = SrsDeck::query()->with('lesson.course')->find($deckId);
        if ($deck === null || ! $user?->isTeacher()) {
            return false;
        }

        if (in_array($deck->visibility, ['system', 'public'], true)) {
            return true;
        }

        if ((int) $deck->user_id === (int) $user->id) {
            return true;
        }

        // Чужая личная колода, в том числе сохранённая студентом.
        if ($deck->user_id !== null) {
            return false;
        }

        if ($deck->lesson_id === null) {
            return true;
        }

        return $deck->lesson?->course?->isTaughtBy($user->teacher_id) === true;
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Импорт SRS-карточек завершён. Добавлено: '.number_format($import->successful_rows).'.';
        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' Ошибок: '.number_format($failedRowsCount).'.';
        }

        return $body;
    }
}
