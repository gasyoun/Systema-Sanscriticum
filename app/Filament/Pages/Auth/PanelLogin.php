<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Facades\Filament;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Models\Contracts\FilamentUser;
use Filament\Pages\Auth\Login;

/**
 * Filament login that keeps H1949: an is_admin account never receives a
 * remember cookie, even when the panel form checkbox is checked.
 */
class PanelLogin extends Login
{
    public function authenticate(): ?LoginResponse
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        $data = $this->form->getState();
        $email = User::normalizeEmail((string) ($data['email'] ?? ''));
        $knownUser = User::query()->where('email', $email)->first();
        $remember = (bool) ($data['remember'] ?? false)
            && ($knownUser?->allowsRememberLogin() ?? true);

        if (! Filament::auth()->attempt($this->getCredentialsFromFormData($data), $remember)) {
            $this->throwFailureValidationException();
        }

        $user = Filament::auth()->user();

        if (
            ($user instanceof FilamentUser) &&
            (! $user->canAccessPanel(Filament::getCurrentPanel()))
        ) {
            Filament::auth()->logout();

            $this->throwFailureValidationException();
        }

        if ($user instanceof User && ! $user->allowsRememberLogin() && filled($user->getRememberToken())) {
            $user->forceFill(['remember_token' => null])->save();
        }

        session()->regenerate();

        return app(LoginResponse::class);
    }
}
