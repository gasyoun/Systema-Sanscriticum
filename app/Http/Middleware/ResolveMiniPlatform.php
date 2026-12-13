<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\MiniApp\MiniContext;
use App\Support\MiniApp\Platform;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Читает платформу из сессии и кладёт MiniContext в контейнер и во все
 * view (переменная $miniContext). Стоит в web-группе: кабинетные страницы
 * получают каркас мини-приложения только при реальном запуске из мессенджера;
 * для обычного браузера сессия пустая — поведение прежнее.
 */
class ResolveMiniPlatform
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = null;

        $platform = Platform::tryFrom((string) session('mini.platform', ''));
        if ($platform !== null) {
            $context = new MiniContext($platform);
            app()->instance(MiniContext::class, $context);
        }

        View::share('miniContext', $context);

        return $next($request);
    }
}
