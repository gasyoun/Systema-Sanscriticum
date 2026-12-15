<?php

use Illuminate\Support\Facades\Route;

// Презентация книги А. А. Зализняка 18.12.2026: регистрация по e-mail
// для тех, кого нет в Telegram (ссылка Zoom уходит письмом за 30 минут
// до эфира отдельным одноразовым отправителем). Форма пишет лид через
// общий LeadController@store (utm_source=zaliznyak_18dec), страница —
// только представление, логика приёма в контроллере лидов.
Route::view('/aaz', 'book-club.presentation-registration')
    ->name('presentation.zaliznyak.show');

// Короткий публичный адрес — /aaz; длинный первый вариант навсегда ведёт туда же.
Route::redirect('/prezentaciya-zaliznyaka-18-12', '/aaz', 301);
