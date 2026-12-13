<?php

declare(strict_types=1);

namespace App\Http\Controllers\MiniApp;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LoginThrottle;
use App\Support\MiniApp\IdentityBinder;
use App\Support\MiniApp\Platform;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Вход в мини-приложении почтой/паролем (для тех, чей id мессенджера ещё не
 * привязан). Логика — зеркало AuthController::login (нормализация email,
 * LoginThrottle, равное время ответа), плюс привязка отложенного запуска:
 * после успешного входа platform id дописывается в пустое поле users.*.
 */
class LoginController extends Controller
{
    public function __construct(private readonly IdentityBinder $identity) {}

    public function show(): Response|View
    {
        if (Auth::check()) {
            return redirect('/app');
        }

        return view('miniapp.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $credentials['email'] = User::normalizeEmail($credentials['email']);
        $email = $credentials['email'];
        $ip = (string) $request->ip();

        if (LoginThrottle::tooManyAttempts($email, $ip)) {
            LoginThrottle::fireLockout($request);

            throw ValidationException::withMessages([
                'email' => [LoginThrottle::LOCKOUT_MESSAGE],
            ]);
        }

        $knownUser = User::where('email', $email)->first();
        $remember = $request->boolean('remember')
            && ! (bool) ($knownUser->is_admin ?? false);

        if (Auth::attempt($credentials, $remember)) {
            LoginThrottle::clear($email, $ip);
            $request->session()->regenerate();

            $user = Auth::user();

            if ($pending = $this->takePending($request)) {
                $bound = $this->identity->bind($user, $pending['platform'], $pending['external_id']);
                $request->session()->put('mini.platform', $pending['platform']->value);
                $request->session()->flash(
                    'status',
                    $bound
                        ? 'Вход выполнен. Ваш аккаунт привязан к '.$pending['platform']->label().' — дальше без пароля.'
                        : 'Вход выполнен. Связать с '.$pending['platform']->label().' не удалось — напишите в поддержку.',
                );
            }

            if ((bool) $user->is_admin) {
                return redirect('/admin');
            }

            return redirect('/app');
        }

        LoginThrottle::hit($email, $ip);
        if (! $knownUser) {
            LoginThrottle::equalizeTiming((string) $request->input('password'));
        }

        return back()->withErrors([
            'email' => 'Неверный email или пароль.',
        ])->onlyInput('email');
    }

    /**
     * Забираем из сессии отложенный запуск (положен SessionController::launch
     * для непривязанного пользователя). Просроченный или битый — null.
     *
     * @return array{platform: Platform, external_id: string}|null
     */
    private function takePending(Request $request): ?array
    {
        $pending = $request->session()->pull('mini.pending');
        if (! is_array($pending)) {
            return null;
        }

        $platform = Platform::tryFrom((string) ($pending['platform'] ?? ''));
        $externalId = (string) ($pending['external_id'] ?? '');
        $expiresAt = (int) ($pending['expires_at'] ?? 0);

        if ($platform === null || $externalId === '' || $expiresAt < now()->timestamp) {
            return null;
        }

        return ['platform' => $platform, 'external_id' => $externalId];
    }
}
