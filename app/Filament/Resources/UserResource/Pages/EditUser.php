<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Support\RoleGate;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Поле buhler_block_club_gate_waiver видно только суперадмину. Даже если
     * обычный админ подменит Livewire-состояние формы, поле не попадёт в save.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! RoleGate::isSuperAdmin()) {
            unset($data['buhler_block_club_gate_waiver']);
        }

        return $data;
    }
}
