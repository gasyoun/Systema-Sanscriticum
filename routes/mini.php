<?php

declare(strict_types=1);

use App\Http\Controllers\MiniApp\EntryController;
use App\Http\Controllers\MiniApp\LoginController;
use App\Http\Controllers\MiniApp\LogoutController;
use App\Http\Controllers\MiniApp\MoreController;
use App\Http\Controllers\MiniApp\SessionController;
use App\Http\Middleware\MiniAppEnabled;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Мини-приложение «самскрте» (Telegram / VK / MAX) — контур /app
|--------------------------------------------------------------------------
| Подключается RouteServiceProvider'ом в группе `web`. Общий рубильник —
| features.mini_app (MiniAppEnabled): OFF → весь контур 404.
*/

Route::middleware(MiniAppEnabled::class)->prefix('app')->name('mini.')->group(function () {
    Route::get('/', [EntryController::class, 'show'])->name('entry');

    // Вход по подписи запуска. Публичный приём подписанных данных — троттлим.
    Route::post('/session', [SessionController::class, 'launch'])
        ->middleware('throttle:10,1')
        ->name('session');

    // Тихое переподключение по запасному токену (cookie потерялась в WebView).
    Route::post('/session/token', [SessionController::class, 'reauthenticate'])
        ->middleware('throttle:30,1')
        ->name('session.token');

    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('login.post');

    Route::post('/logout', [LogoutController::class, 'store'])->name('logout');

    Route::get('/more', [MoreController::class, 'show'])->middleware('auth')->name('more');
});
