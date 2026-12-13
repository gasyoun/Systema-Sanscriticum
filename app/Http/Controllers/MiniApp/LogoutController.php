<?php

declare(strict_types=1);

namespace App\Http\Controllers\MiniApp;

use App\Http\Controllers\Controller;
use App\Support\MiniApp\MiniTokenIssuer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Выход из мини-приложения: гасим и обычную сессию, и запасной токен.
 */
class LogoutController extends Controller
{
    public function __construct(private readonly MiniTokenIssuer $tokens) {}

    public function store(Request $request): RedirectResponse
    {
        if (Auth::check()) {
            $this->tokens->revokeAll(Auth::user());
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/app');
    }
}
