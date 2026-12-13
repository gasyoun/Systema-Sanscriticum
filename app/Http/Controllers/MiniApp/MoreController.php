<?php

declare(strict_types=1);

namespace App\Http\Controllers\MiniApp;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

/**
 * «Ещё» — пятая вкладка мини-приложения: ссылки на расписание, помощь,
 * сообщения, поддержку и полную версию сайта + выход.
 */
class MoreController extends Controller
{
    public function show(): View
    {
        return view('miniapp.more');
    }
}
