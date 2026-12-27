<?php

namespace App\Filament\Resources\CourseResource\Pages;

use App\Filament\Resources\CourseResource;
use App\Support\RoleGate;
use Filament\Resources\Pages\EditRecord;

class EditCourse extends EditRecord
{
    protected static string $resource = CourseResource::class;

    /** Подтянуть со-преподов из pivot в репитер формы. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Секция ставки скрыта у учителя, но fill всё равно кладёт salary_*
        // и co_teachers в состояние Livewire. Со-препод видит чужую ставку.
        if (! RoleGate::adminOnly()) {
            unset($data['salary_type'], $data['salary_value'], $data['teacher_id'], $data['co_teachers']);

            return $data;
        }

        $data['co_teachers'] = $this->record->teachers->map(fn ($t) => [
            'teacher_id' => $t->id,
            'salary_type' => $t->pivot->salary_type,
            'salary_value' => $t->pivot->salary_value,
        ])->all();

        return $data;
    }

    /**
     * Скрытый тогл не должен попасть в запись из состояния Livewire:
     * учитель иначе архивирует курс и закрывает кабинет оплатившим.
     * Цену брони, цену пробного, гостевое место и семью потоков
     * сохраняет только администратор.
     * Предшественника программы и номер первого занятия — тоже только администратор.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = CourseResource::withoutAdminCommercialFields($data);
        $data = CourseResource::withoutAdminProgrammeFields($data);
        $data = CourseResource::withoutAdminFamilyField($data);

        if (! RoleGate::adminOnly()) {
            unset($data['is_active']);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        // Пустой co_teachers у учителя иначе снял бы со-преподов с курса.
        if (! RoleGate::adminOnly()) {
            return;
        }

        CourseResource::syncCoTeachers($this->record, $this->data['co_teachers'] ?? []);
    }
}
