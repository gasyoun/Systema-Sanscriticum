<?php

namespace App\Filament\Imports;

use App\Mail\StudentWelcomeMail;
use App\Models\User;
use App\Support\RoleGate;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class UserImporter extends Importer
{
    protected static ?string $model = User::class;

    private ?string $plainPassword = null;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('name')
                ->requiredMapping()
                ->rules(['required', 'max:255'])
                ->label('Имя'),

            ImportColumn::make('email')
                ->requiredMapping()
                ->rules(['required', 'email', 'max:255'])
                ->label('Email'),
        ];
    }

    public function resolveRecord(): ?User
    {
        abort_unless(RoleGate::adminOnly(), 403);

        // Ищем студента по email. Если такого нет — создаем нового.
        $user = User::firstOrNew([
            'email' => $this->data['email'],
        ]);

        // Новый ученик получает свой пароль. Письмо уходит после сохранения.
        if (! $user->exists) {
            $this->plainPassword = Str::password(12, symbols: false);
            $user->password = Hash::make($this->plainPassword);
        }

        return $user;
    }

    // Этот хук срабатывает сразу ПОСЛЕ того, как студент сохранен в базу
    protected function afterSave(): void
    {
        // Достаем ID группы, которую ты выбрал во всплывающем окне перед импортом
        $groupId = $this->options['group_id'] ?? null;

        if ($groupId) {
            // Привязываем студента к группе (syncWithoutDetaching не удалит его старые группы, если они есть)
            $this->record->groups()->syncWithoutDetaching([$groupId]);
        }

        if ($this->plainPassword !== null && $this->record instanceof User) {
            $this->record->forceFill(['welcome_email_sent_at' => now()])->save();
            Mail::to($this->record->email)->send(new StudentWelcomeMail($this->record, $this->plainPassword));
            $this->plainPassword = null;
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Импорт студентов завершен. Успешно загружено: '.number_format($import->successful_rows).'.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' Ошибок: '.number_format($failedRowsCount).'.';
        }

        return $body;
    }
}
