{{--
    Публичный лендинг подписки на личный кабинет (ADR-0018).

    Источник контракта — голосовой запуск MG 23-11-2026: помимо разовых
    курсов кабинет должен приносить ежемесячный доход, поэтому страница
    продаёт МЕСЯЧНУЮ лестницу Базовый / Оптимальный / Максимальный / Премиум
    с ИИ-функциями в тарифах. С 01-12-2026 страница публична; единственный
    гейт — MembershipController::landing (features.club_membership, иначе 404).
    Подписи уровней приходят из $labels (LadderV2), а не из разметки: при
    включённой лестнице ни одно имя не должно остаться захардкоженным.

    Правила, которые пережили редизайн:
    1. Цены — из строк БД (месячные тарифы курса `club`); fallback на
       membership.tiers.*.monthly_price — только если строки нет вовсе.
       Чекаут-ссылка — только у активного тарифа.
    2. Top не продаётся (без чекаута, плашка «Позже») — отдельный go/no-go.
    3. «Проверка домашних заданий» не входит ни в один тариф — подписка
       существует, чтобы кураторов финансировать, а не расходовать.
    4. Никаких «доступ будет отозван»: продление ручное, автосписаний нет.
    5. «2 пробных ИИ-запроса» — решение MG из голосового; при переводе
       страницы в публичный запуск завести в config/membership.php.
    Годовые тарифы «в записи» (5 500/20 000/35 000) и клубные 3/12 мес
    (5 700/20 400) с витрины сняты — на странице их нет, включая цифры.
--}}
@extends('layouts.shop')

@section('title', 'Подписка на личный кабинет')

@php
    $metaDescription = 'Подписка на личный кабинет Общества ревнителей санскрита: тренажёры и игры, напоминания о платежах и грамотные ответы ИИ на основе оцифрованных грамматик школы.';
@endphp
@section('meta_description', $metaDescription)

@push('head')
    {{-- OG-стиллы H3650 сохранены: клуб и базовый уровень. --}}
    <meta property="og:title" content="Подписка на личный кабинет">
    <meta property="og:image" content="{{ asset('images/og-membership-club.webp') }}?v=h3650">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Подписка на личный кабинет — архив записей и ИИ-ответы по грамматикам">
    <meta property="og:image" content="{{ asset('images/og-membership-basic.webp') }}?v=h3650">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="{{ $ladderV2 ? $labels['basic'] : 'Базовый' }} — улучшенный кабинет без архива видео">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:image" content="{{ asset('images/og-membership-club.webp') }}?v=h3650">
@endpush

@section('content')
<div class="min-h-screen bg-[#0A0D14] text-white py-16 lg:py-24 relative overflow-hidden font-sans">

    <div class="absolute top-0 left-1/4 w-96 h-96 bg-brand/10 rounded-full blur-[120px] pointer-events-none"></div>
    <div class="absolute bottom-1/4 right-0 w-[500px] h-[500px] bg-indigo-500/10 rounded-full blur-[150px] pointer-events-none"></div>

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-12 relative z-10">

        {{-- ═══════════ Заголовок ═══════════ --}}
        <div class="text-center mb-16">
            <span class="block text-[#38BDF8] text-xs font-bold uppercase tracking-[0.18em] mb-4">Членство школы</span>
            <h1 class="text-4xl md:text-5xl lg:text-6xl font-extrabold text-white tracking-tight mb-6">
                Подписка на личный кабинет
            </h1>
            <p class="text-lg md:text-xl text-slate-400 max-w-3xl mx-auto leading-relaxed mb-4">
                Помимо разовых курсов — ежемесячная подписка на кабинет: тренажёры и игры,
                напоминания о платежах и грамотные ответы ИИ на основе оцифрованных грамматик школы.
            </p>
            <p class="text-base text-slate-500 max-w-3xl mx-auto leading-relaxed">
                Ответы строятся на материалах школы, а не «что нейросеть порождает».
                Живые курсы с преподавателем идут отдельно — подписка их не заменяет.
            </p>
        </div>

        {{-- ═══════════ Месячная лестница ═══════════ --}}
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-6 mb-20">

            {{-- Свободный --}}
            <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-7 flex flex-col">
                <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Free</p>
                <h2 class="text-xl font-extrabold text-white mb-1">{{ $ladderV2 ? $labels['free'] : 'Свободный' }}</h2>
                <div class="flex items-baseline gap-1.5 mb-1">
                    <span class="text-3xl font-extrabold text-white tabular-nums">0</span>
                    <span class="text-slate-400 font-bold text-sm">₽/мес</span>
                </div>
                <p class="text-sm text-slate-500 mb-5">Навсегда. Очень урезанный.</p>
                <ul class="space-y-2.5 mb-5">
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Игры и открытые уроки — без ограничений</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>2 пробных ИИ-запроса</span>
                    </li>
                </ul>
                <p class="text-[11px] font-bold uppercase tracking-widest text-slate-500 mb-2.5">Не входит</p>
                <ul class="space-y-2.5 mb-7">
                    <li class="flex items-start gap-2.5 text-slate-500 text-sm leading-relaxed">
                        <i class="fas fa-xmark text-rose-400/70 mt-1"></i>
                        <span>Напоминания, когда платить</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-500 text-sm leading-relaxed">
                        <i class="fas fa-xmark text-rose-400/70 mt-1"></i>
                        <span>Библиотека и ответы по грамматикам</span>
                    </li>
                </ul>
                <div class="mt-auto">
                    @auth
                        <a href="{{ route('student.dashboard') }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 text-white text-sm font-bold rounded-xl transition-all">
                            Открыть кабинет
                        </a>
                    @else
                        <a href="{{ route('login') }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 text-white text-sm font-bold rounded-xl transition-all">
                            Завести бесплатный кабинет
                        </a>
                    @endauth
                </div>
            </div>

            {{-- Базовый --}}
            @php
                $basicOptions = collect($basicTariffs ?? [])->map(fn ($t) => [
                    'months' => (int) $t->membership_months,
                    'label' => match ((int) $t->membership_months) { 3 => '3 мес (−5%)', 12 => '12 мес (−15%)', default => '1 мес' },
                    'price' => number_format((float) $t->price, 0, '.', ' '),
                    'suffix' => match ((int) $t->membership_months) { 3 => '₽/квартал', 12 => '₽/год', default => '₽/мес' },
                    'cta' => match ((int) $t->membership_months) { 3 => 'Оплатить квартал', 12 => 'Оплатить год', default => 'Оплатить месяц' },
                    'url' => route('checkout.show', $t),
                ])->values();
            @endphp
            <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-7 flex flex-col"
                 @if($basicOptions->count() > 1) x-data="{ term: 0, options: {{ Js::from($basicOptions) }} }" @endif>
                <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Basic</p>
                <h2 class="text-xl font-extrabold text-white mb-1">{{ $ladderV2 ? $labels['basic'] : 'Базовый' }}</h2>
                <div class="flex items-baseline gap-1.5 mb-1">
                    @if($basicOptions->count() > 1)
                        <span class="text-3xl font-extrabold text-white tabular-nums" x-text="options[term].price">{{ number_format((float) $basicPrice, 0, '.', ' ') }}</span>
                        <span class="text-slate-400 font-bold text-sm" x-text="options[term].suffix">₽/мес</span>
                    @else
                        <span class="text-3xl font-extrabold text-white tabular-nums">{{ number_format((float) $basicPrice, 0, '.', ' ') }}</span>
                        <span class="text-slate-400 font-bold text-sm">₽/мес</span>
                    @endif
                </div>
                <p class="text-sm text-slate-500 mb-4">Кабинет под контролем.</p>
                @if($basicOptions->count() > 1)
                    <div class="flex flex-wrap gap-1.5 mb-5">
                        <template x-for="(opt, idx) in options" :key="opt.months">
                            <button type="button"
                                    @click="term = idx"
                                    :class="term === idx ? 'bg-[#38BDF8]/20 border-[#38BDF8] text-[#38BDF8]' : 'bg-[#141A28] border-[#1F2636] text-slate-400 hover:text-white'"
                                    class="px-2.5 py-1 rounded-lg border text-xs font-bold transition-colors"
                                    x-text="opt.label"></button>
                        </template>
                    </div>
                @endif
                <ul class="space-y-2.5 mb-7">
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Напоминания: когда и сколько платить</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Улучшенный кабинет и льготы</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Библиотека и стандартные упражнения</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-500 text-sm leading-relaxed">
                        <i class="fas fa-xmark text-rose-400/70 mt-1"></i>
                        <span>ИИ-ответы по грамматикам — не входят</span>
                    </li>
                </ul>
                <div class="mt-auto">
                    @if($basicOptions->count() > 1)
                        <a :href="options[term].url"
                           href="{{ $basicTariff ? route('checkout.show', $basicTariff) : ($basicOptions->first()['url'] ?? '#') }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 text-white text-sm font-bold rounded-xl transition-all"
                           x-text="options[term].cta">
                            Оплатить месяц
                        </a>
                    @elseif($basicTariff && $basicTariff->is_active)
                        <a href="{{ route('checkout.show', $basicTariff) }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 text-white text-sm font-bold rounded-xl transition-all">
                            Оплатить месяц
                        </a>
                    @else
                        <span class="flex items-center justify-center w-full px-4 py-3 bg-[#0D1119] border border-[#1F2636] text-slate-500 text-sm font-bold rounded-xl">
                            Появится к запуску
                        </span>
                    @endif
                </div>
            </div>

            {{-- Клуб — продвинутый доступ --}}
            @php
                $clubOptions = collect($clubTariffs ?? [])->map(fn ($t) => [
                    'months' => (int) $t->membership_months,
                    'label' => match ((int) $t->membership_months) { 3 => '3 мес (−5%)', 12 => '12 мес (−15%)', default => '1 мес' },
                    'price' => number_format((float) $t->price, 0, '.', ' '),
                    'suffix' => match ((int) $t->membership_months) { 3 => '₽/квартал', 12 => '₽/год', default => '₽/мес' },
                    'cta' => match ((int) $t->membership_months) { 3 => 'Оплатить квартал', 12 => 'Оплатить год', default => 'Оплатить месяц' },
                    'url' => route('checkout.show', $t),
                ])->values();
            @endphp
            <div class="bg-[#101521] border border-[#38BDF8]/50 rounded-2xl p-7 flex flex-col relative shadow-[0_0_40px_rgba(56,189,248,0.08)]"
                 @if($clubOptions->count() > 1) x-data="{ term: 0, options: {{ Js::from($clubOptions) }} }" @endif>
                <span class="absolute -top-3 left-1/2 -translate-x-1/2 bg-[#38BDF8] text-[#06283C] text-[10px] font-black uppercase tracking-widest rounded-full px-3 py-1 whitespace-nowrap">Продвинутый доступ</span>
                <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2 mt-1">Club</p>
                <h2 class="text-xl font-extrabold text-white mb-1">{{ $ladderV2 ? $labels['club'] : 'Клуб' }}</h2>
                <div class="flex items-baseline gap-1.5 mb-1">
                    @if($clubOptions->count() > 1)
                        <span class="text-3xl font-extrabold text-white tabular-nums" x-text="options[term].price">{{ number_format((float) $clubPrice, 0, '.', ' ') }}</span>
                        <span class="text-slate-400 font-bold text-sm" x-text="options[term].suffix">₽/мес</span>
                    @else
                        <span class="text-3xl font-extrabold text-white tabular-nums">{{ number_format((float) $clubPrice, 0, '.', ' ') }}</span>
                        <span class="text-slate-400 font-bold text-sm">₽/мес</span>
                    @endif
                </div>
                <p class="text-sm text-slate-500 mb-4">Для тех, кто учится всерьёз.</p>
                @if($clubOptions->count() > 1)
                    <div class="flex flex-wrap gap-1.5 mb-5">
                        <template x-for="(opt, idx) in options" :key="opt.months">
                            <button type="button"
                                    @click="term = idx"
                                    :class="term === idx ? 'bg-[#38BDF8]/20 border-[#38BDF8] text-[#38BDF8]' : 'bg-[#141A28] border-[#1F2636] text-slate-400 hover:text-white'"
                                    class="px-2.5 py-1 rounded-lg border text-xs font-bold transition-colors"
                                    x-text="opt.label"></button>
                        </template>
                    </div>
                @endif
                <ul class="space-y-2.5 mb-7">
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Всё из тарифа «{{ $ladderV2 ? $labels['basic'] : 'Базовый' }}»</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Коша-словарь (5 000 частых лемм × 12 словарей CDSL)</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Конкорданс грамматик (48 уроков Бюлера × Уитни × Зализняк × Кочергина) и тренажёры VisualDCS</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Методички к учебникам Бюлера, Кочергиной и Апте</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-wand-magic-sparkles text-[#38BDF8] mt-1"></i>
                        <span>Грамотные ответы ИИ по всем пройденным курсам</span>
                    </li>
                </ul>
                <div class="mt-auto">
                    @if($clubOptions->count() > 1)
                        <a :href="options[term].url"
                           href="{{ $clubTariff ? route('checkout.show', $clubTariff) : ($clubOptions->first()['url'] ?? '#') }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-brand hover:bg-brand/90 text-white text-sm font-bold rounded-xl transition-all"
                           x-text="options[term].cta">
                            Оплатить месяц
                        </a>
                    @elseif($clubTariff && $clubTariff->is_active)
                        <a href="{{ route('checkout.show', $clubTariff) }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-brand hover:bg-brand/90 text-white text-sm font-bold rounded-xl transition-all">
                            Оплатить месяц
                        </a>
                    @else
                        <span class="flex items-center justify-center w-full px-4 py-3 bg-[#0D1119] border border-[#1F2636] text-slate-500 text-sm font-bold rounded-xl">
                            Появится к запуску
                        </span>
                    @endif
                </div>
            </div>

            {{-- Top --}}
            <div class="bg-[#101521] border {{ ($topEnabled ?? false) ? 'border-amber-400/50' : 'border-dashed border-[#1F2636] opacity-80' }} rounded-2xl p-7 flex flex-col relative">
                @if(! ($topEnabled ?? false))
                    <span class="absolute right-5 top-5 bg-amber-400/10 border border-amber-400/40 text-amber-300 text-[10px] font-black uppercase tracking-widest rounded-full px-3 py-1">Позже</span>
                @endif
                <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Top</p>
                <h2 class="text-xl font-extrabold text-white mb-1">{{ $ladderV2 ? $labels['top'] : 'Максимальный' }}</h2>
                <div class="flex items-baseline gap-1.5 mb-1">
                    <span class="text-3xl font-extrabold text-white tabular-nums">{{ number_format((float) $topPrice, 0, '.', ' ') }}</span>
                    <span class="text-slate-400 font-bold text-sm">₽/мес</span>
                </div>
                <p class="text-sm text-slate-500 mb-5">Для работы с корпусом и первоисточниками.</p>
                <ul class="space-y-2.5 mb-7">
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Всё из тарифа «{{ $ladderV2 ? $labels['club'] : 'Клуб' }}»</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-magnifying-glass text-[#38BDF8] mt-1"></i>
                        <span><strong>«Пахтание океана»</strong> — веб-поиск по корпусу санскритских текстов</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-video text-[#38BDF8] mt-1"></i>
                        <span>Запросы по стенограммам, презентациям и видео любого курса</span>
                    </li>
                </ul>
                <div class="mt-auto">
                    @if(($topEnabled ?? false) && $topTariff && $topTariff->is_active)
                        <a href="{{ route('checkout.show', $topTariff) }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-amber-400 hover:bg-amber-300 text-[#0B0E17] text-sm font-bold rounded-xl transition-all">
                            Оплатить месяц
                        </a>
                    @else
                        <span class="flex items-center justify-center w-full px-4 py-3 bg-[#0D1119] border border-[#1F2636] text-slate-500 text-sm font-bold rounded-xl">
                            Появится к запуску
                        </span>
                    @endif
                </div>
            </div>
        </div>

        {{-- ═══════════ Что входит ═══════════ --}}
        <div class="mb-16">
            <h2 class="text-3xl font-extrabold text-white text-center mb-3">Что входит</h2>
            <p class="text-slate-500 text-center max-w-2xl mx-auto mb-10">
                Пробные ИИ-запросы — у всех; дальше объём доступа зависит от тарифа.
            </p>

            <div class="overflow-x-auto">
                <table class="w-full text-sm min-w-[560px]">
                    <thead>
                        <tr class="border-b border-[#1F2636]">
                            <th class="text-left py-3 pr-4 text-[11px] font-black uppercase tracking-widest text-slate-500"><span class="sr-only">Возможность</span></th>
                            <th class="text-center py-3 px-2 text-[11px] font-black uppercase tracking-widest text-slate-500">{{ $ladderV2 ? $labels['free'] : 'Свободный' }}</th>
                            <th class="text-center py-3 px-2 text-[11px] font-black uppercase tracking-widest text-slate-500">{{ $ladderV2 ? $labels['basic'] : 'Базовый' }}</th>
                            <th class="text-center py-3 px-2 text-[11px] font-black uppercase tracking-widest text-[#38BDF8]">{{ $ladderV2 ? $labels['club'] : 'Клуб' }}</th>
                            <th class="text-center py-3 px-2 text-[11px] font-black uppercase tracking-widest text-slate-500">{{ $ladderV2 ? $labels['top'] : 'Top' }}</th>
                        </tr>
                    </thead>
                    <tbody class="text-slate-300">
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">Игры и открытые уроки</td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">Пробные ИИ-запросы</td>
                            <td class="text-center py-3 px-2 text-white font-bold tabular-nums">2</td>
                            <td class="text-center py-3 px-2 text-white font-bold tabular-nums">2</td>
                            <td class="text-center py-3 px-2 text-white font-bold tabular-nums">2</td>
                            <td class="text-center py-3 px-2 text-white font-bold tabular-nums">2</td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">Напоминания, когда платить</td>
                            <td class="text-center py-3 px-2"><i class="fas fa-xmark text-rose-400/60"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">Библиотека и стандартные упражнения</td>
                            <td class="text-center py-3 px-2"><i class="fas fa-xmark text-rose-400/60"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">ИИ-ответы на основе оцифрованных грамматик</td>
                            <td class="text-center py-3 px-2"><i class="fas fa-xmark text-rose-400/60"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-xmark text-rose-400/60"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">…по каким курсам</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-white font-bold">пройденным</td>
                            <td class="text-center py-3 px-2 text-white font-bold">любым</td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">Запросы по стенограммам, презентациям и видео</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">Коша-словарь, Конкорданс грамматик, VisualDCS и методички</td>
                            <td class="text-center py-3 px-2"><i class="fas fa-xmark text-rose-400/60"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-xmark text-rose-400/60"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                        </tr>
                        <tr class="border-b border-white/5">
                            <td class="py-3 pr-4">«Пахтание океана» — поиск по корпусу текстов</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2"><i class="fas fa-check text-emerald-400"></i></td>
                        </tr>
                        <tr>
                            <td class="py-3 pr-4">Проверка домашних заданий</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                            <td class="text-center py-3 px-2 text-slate-600">—</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- ═══════════ Подробно о каждом направлении ═══════════ --}}
        <div class="mb-16 max-w-4xl mx-auto">
            <h2 class="text-3xl font-extrabold text-white text-center mb-3">Подробно о каждом направлении</h2>
            <p class="text-slate-400 text-center max-w-2xl mx-auto mb-10 text-sm">
                Что именно вы получаете в тарифе за {{ number_format((float) $clubPrice, 0, '.', ' ') }} ₽ и зачем нужен тариф за {{ number_format((float) $topPrice, 0, '.', ' ') }} ₽.
            </p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-6">
                    <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Клуб и Top</p>
                    <h3 class="text-lg font-bold text-white mb-2">Коша-словарь</h3>
                    <p class="text-slate-400 text-sm leading-relaxed">
                        Частотный указатель по корпусу DCS (5 000 самых употребительных лемм из 66 355 индексированных). Для каждого слова видны частота в текстах и сверка сразу по 12 словарям CDSL (MW, PWG, PWK, AP, GRA, SKD и др.) с поиском по IAST и SLP1.
                    </p>
                </div>
                <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-6">
                    <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Клуб и Top</p>
                    <h3 class="text-lg font-bold text-white mb-2">Конкорданс грамматик и VisualDCS</h3>
                    <p class="text-slate-400 text-sm leading-relaxed">
                        Поурочный указатель по 48 урокам Бюлера, сопоставленный с «Учебником санскрита» Кочергиной, очерком Зализняка (1978), грамматикой Уитни и «Фразами» Кнауэра — с разбором исключений. Плюс полный доступ к тренажёрам VisualDCS (глагол, имя, пассаж).
                    </p>
                </div>
                <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-6">
                    <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Клуб и Top</p>
                    <h3 class="text-lg font-bold text-white mb-2">Методички к учебникам</h3>
                    <p class="text-slate-400 text-sm leading-relaxed">
                        15 методических пособий и комментариев к учебникам Г. Бюлера (1923), В. А. Кочергиной (1998) и синтаксису В. С. Апте (1885): разбор спорных правил, корпусные уточнения, отсылки и упражнения прямо в кабинете.
                    </p>
                </div>
                <div class="bg-[#101521] border border-amber-400/40 rounded-2xl p-6">
                    <p class="text-[11px] font-black uppercase tracking-widest text-amber-300 mb-2">Только Top ({{ number_format((float) $topPrice, 0, '.', ' ') }} ₽/мес)</p>
                    <h3 class="text-lg font-bold text-white mb-2">«Пахтание океана»</h3>
                    <p class="text-slate-400 text-sm leading-relaxed">
                        Веб-версия полнотекстового поиска по корпусу санскритских текстов: быстрая выдача параллельных мест, контекстов и редких форм для переводчиков, преподавателей и исследователей.
                    </p>
                </div>
            </div>
        </div>

        {{-- ═══════════ Честные подписи ═══════════ --}}
        <div class="space-y-6 max-w-3xl mx-auto mb-16">
            <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-6">
                <p class="text-white font-bold mb-2">Оплата вперед, продление ручное</p>
                <p class="text-slate-400 text-sm leading-relaxed">
                    Подписка не привязывает карту и не списывает деньги сама. Оплачен месяц —
                    месяц работает; продлеваете вы, а не банк. Если оплатить заранее, новый срок
                    прибавится к текущему, а не начнется заново. Не продлили — подписка просто
                    закончилась в оплаченный день.
                </p>
            </div>

            <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-6">
                <p class="text-white font-bold mb-2">Проверка домашних заданий — не входит ни в один тариф</p>
                <p class="text-slate-400 text-sm leading-relaxed">
                    Принципиально: подписка существует, чтобы кураторов финансировать,
                    а не расходовать. Живые курсы с преподавателем, проверкой домашних
                    заданий и сертификатом идут отдельно.
                </p>
                <a href="{{ route('shop.index') }}"
                   class="mt-4 inline-flex items-center gap-2 px-5 py-2.5 bg-[#0A0D14] border border-[#1F2636] hover:border-[#38BDF8]/60 text-[#38BDF8] text-sm font-bold rounded-xl transition-all">
                    <i class="fas fa-graduation-cap"></i>
                    Выбрать курс
                </a>
            </div>

            <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-6">
                <p class="text-white font-bold mb-2">Скидки за квартал и год</p>
                <p class="text-slate-400 text-sm leading-relaxed">
                    При оплате за 3 месяца действует скидка 5%, при оплате за 12 месяцев — 15%.
                    Переключить срок можно прямо в карточке тарифа выше.
                </p>
            </div>
        </div>

    </div>
</div>
@endsection
