<?php

namespace App\Filament\Pages\Auth;

use App\Support\LegacyImportPassword;
use Filament\Facades\Filament;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Illuminate\Validation\ValidationException;

/**
 * Панельный вход не принимает общий пароль старого импорта.
 * Remember для is_admin по-прежнему режет PanelLogin.
 */
class GuardedPanelLogin extends PanelLogin
{
    public function authenticate(): ?LoginResponse
    {
        $password = (string) ($this->form->getState()['password'] ?? '');
        $response = parent::authenticate();

        if ($response !== null && LegacyImportPassword::matches($password)) {
            Filament::auth()->logout();
            session()->invalidate();
            session()->regenerateToken();

            throw ValidationException::withMessages([
                'data.email' => LegacyImportPassword::MESSAGE,
            ]);
        }

        return $response;
    }
}
