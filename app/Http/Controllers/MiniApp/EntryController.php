<?php

declare(strict_types=1);

namespace App\Http\Controllers\MiniApp;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /app — точка входа мини-приложения.
 * Авторизованному показывать загрузчик нечего — сразу в кабинет;
 * остальным отдаём страницу с boot-скриптом (обнаружение платформы,
 * проверка запуска, тихое переподключение по запасному токену).
 */
class EntryController extends Controller
{
    public function show(): Response|View
    {
        if (Auth::check()) {
            return redirect()->route('student.dashboard');
        }

        return view('miniapp.entry');
    }
}
