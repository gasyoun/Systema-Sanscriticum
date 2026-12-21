<?php

declare(strict_types=1);

namespace App\Filament\Resources\SrsCardResource\Pages;

use App\Filament\Resources\SrsCardResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

class EditSrsCard extends EditRecord
{
    protected static string $resource = SrsCardResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Imported media and alternate answers are not fields of this form.
        $editable = Arr::only($data['fields'] ?? [], ['devanagari', 'iast', 'cyrillic', 'translation']);
        $data['fields'] = array_replace($this->getRecord()->fields ?? [], $editable);

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
