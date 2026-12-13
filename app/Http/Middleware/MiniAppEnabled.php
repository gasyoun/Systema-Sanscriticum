<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Гейт контура /app: при features.mini_app = false весь мини-контур отдаёт
 * 404 — сайт и кабинет при этом не меняются ни на байт.
 */
class MiniAppEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('features.mini_app'), 404);

        return $next($request);
    }
}
