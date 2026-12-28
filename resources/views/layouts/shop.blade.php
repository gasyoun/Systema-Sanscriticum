{{-- resources/views/layouts/shop.blade.php --}}
<!DOCTYPE html>
<html lang="ru" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ \App\Support\SeoTitle::render($__env->yieldContent('title', 'Магазин курсов')) }}</title>
    {{-- SEO-META-1: fallback description for every shop page; child views override via @section('meta_description') --}}
    <meta name="description" content="{{ \Illuminate\Support\Str::limit(trim(strip_tags($__env->yieldContent('meta_description', 'Общество ревнителей санскрита: курсы санскрита и хинди, преподаватели, статьи и материалы.'))), 160) }}">
    {{-- This layout also serves personal links, receipts and staff reports. --}}
    @unless(request()->route()?->hasParameter('token') || request()->routeIs('*.claim.*', 'payment.*', 'checkout.*', 'gift.verify', 'survey.funnel', 'certificate.verify'))
        @include('partials.share-card')
    @endunless
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=2">
    {{-- H6211 Low-1: PNG 512 + apple-touch + публичный манифест (иконка в мобильной выдаче) --}}
    <link rel="icon" type="image/png" sizes="512x512" href="{{ asset('images/icon-512.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/icon-180.png') }}">
    <link rel="manifest" href="{{ asset('manifest-site.webmanifest') }}">

    {{-- Tailwind + шрифты/FontAwesome со своего сервера (152-ФЗ: без Google Fonts и cdnjs) --}}
    @include('partials.tailwind-cdn')
    @vite('resources/css/fonts.css')
    @vite('resources/js/global-search.js') {{-- H7590 — лоадер поиска в шапке (Fuse.js лениво) --}}

<style>
        [x-cloak] { display: none !important; }
        body { font-family: 'Nunito Sans', sans-serif; }

        .custom-scrollbar::-webkit-scrollbar { width: 6px; }
        .custom-scrollbar::-webkit-scrollbar-track { background: transparent; }
        .custom-scrollbar::-webkit-scrollbar-thumb { background: #1F2636; border-radius: 10px; }
        .custom-scrollbar::-webkit-scrollbar-thumb:hover { background: #E85C24; }
    </style>

    {{-- Livewire styles — должны быть в <head>, иначе wire:loading элементы видны до загрузки JS --}}
    @livewireStyles

    {{-- H2378: shop-wide Metrika (card/checkout goals were 0 without this) --}}
    @include('partials.shop-metrika')
    {{-- Пиксель VK Ads на всю витрину; после Метрики — оборачивает shopReachGoal --}}
    @include('partials.shop-vk-pixel')

    @stack('head')
</head>

<body class="bg-[#0A0D14] text-slate-200 antialiased min-h-screen flex flex-col">

    {{-- ═══════════════ ШАПКА ═══════════════ --}}
    <header class="sticky top-0 w-full z-40 bg-[#0A0D14]/90 backdrop-blur-md border-b border-[#1F2636]">
        <div class="container mx-auto px-4 py-3 md:py-4 flex justify-between items-center gap-4">

            {{-- Логотип + бренд → на главную сайта (не в магазин) --}}
            <a href="{{ url('/') }}" class="flex items-center gap-3 group shrink-0">
                <img src="{{ asset('images/logo.png') }}"
                     alt="Общество ревнителей санскрита"
                     class="w-auto h-10 md:h-12 object-contain group-hover:scale-105 transition-transform duration-300">
                <div class="hidden sm:flex flex-col leading-tight">
                    <span class="text-sm md:text-base font-bold text-white group-hover:text-brand transition-colors"
                          style="font-family: 'Charter', 'Georgia', serif;">
                        Ревнители санскрита
                    </span>
                    <span class="text-[10px] md:text-xs text-slate-500 uppercase tracking-widest">
                        Магазин курсов
                    </span>
                </div>
            </a>

            {{-- Центральная навигация --}}
            <nav class="hidden md:flex items-center gap-1">
                <a href="{{ route('shop.index') }}"
                   class="px-4 py-2 text-sm font-semibold text-slate-300 hover:text-white hover:bg-[#1F2636] rounded-lg transition-all
                          {{ request()->routeIs('shop.*') && ! request()->routeIs('shop.materials') ? 'text-white bg-[#1F2636]' : '' }}">
                    Все курсы
                </a>
                <a href="{{ route('teachers.index') }}"
                   class="px-4 py-2 text-sm font-semibold text-slate-300 hover:text-white hover:bg-[#1F2636] rounded-lg transition-all
                          {{ request()->routeIs('teachers.*') ? 'text-white bg-[#1F2636]' : '' }}">
                    Преподаватели
                </a>
                <a href="{{ route('shop.materials') }}"
                   class="px-4 py-2 text-sm font-semibold text-slate-300 hover:text-white hover:bg-[#1F2636] rounded-lg transition-all
                          {{ request()->routeIs('shop.materials') ? 'text-white bg-[#1F2636]' : '' }}">
                    Материалы
                </a>
                <a href="{{ route('slovar.index') }}"
                   class="px-4 py-2 text-sm font-semibold text-slate-300 hover:text-white hover:bg-[#1F2636] rounded-lg transition-all
                          {{ request()->routeIs('slovar.*') ? 'text-white bg-[#1F2636]' : '' }}">
                    Словарь
                </a>
                <a href="{{ route('articles.index') }}"
                   class="px-4 py-2 text-sm font-semibold text-slate-300 hover:text-white hover:bg-[#1F2636] rounded-lg transition-all">
                    Блог
                </a>
                <a href="/"
                   class="px-4 py-2 text-sm font-semibold text-slate-300 hover:text-white hover:bg-[#1F2636] rounded-lg transition-all">
                    О школе
                </a>
            </nav>

            {{-- Правый блок: Войти / Аккаунт --}}
            <div class="flex items-center gap-2 md:gap-3 shrink-0">

                {{-- H7590 — глобальный поиск (клиентский индекс + /poisk/{q}) --}}
                @include('partials.global-search', ['variant' => 'dark'])

                {{-- Контакты для темной шапки магазина --}}
@include('partials.contacts-bar', ['variant' => 'dark'])

{{-- Разделитель --}}
@if(config('social.phone') || config('social.email'))
    <div class="hidden sm:block w-px h-6 bg-[#1F2636]"></div>
@endif
                @auth
                    <div x-data="{ userMenu: false }" class="relative" @click.outside="userMenu = false">
                        <button @click="userMenu = !userMenu"
                                class="flex items-center gap-2 px-3 md:px-4 py-2 rounded-xl bg-[#111622] border border-[#1F2636] hover:border-brand transition-all">
                            <div class="w-7 h-7 rounded-lg bg-brand text-white text-sm font-extrabold flex items-center justify-center shrink-0">
                                {{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}
                            </div>
                            <span class="hidden sm:inline text-sm font-semibold text-white max-w-[140px] truncate">
                                {{ auth()->user()->name }}
                            </span>
                            <i class="fas fa-chevron-down text-xs text-slate-500 transition-transform"
                               :class="{ 'rotate-180': userMenu }"></i>
                        </button>

                        <div x-show="userMenu" x-cloak
                             x-transition:enter="transition ease-out duration-150"
                             x-transition:enter-start="opacity-0 -translate-y-1"
                             x-transition:enter-end="opacity-100 translate-y-0"
                             class="absolute right-0 mt-2 w-56 bg-[#111622] rounded-xl shadow-2xl border border-[#1F2636] py-2 z-50">

                            <a href="{{ route('student.dashboard') }}"
                               class="flex items-center gap-3 px-4 py-2.5 text-sm font-medium text-slate-300 hover:bg-[#1F2636] hover:text-brand transition">
                                <i class="fas fa-graduation-cap w-4 text-center text-[#38BDF8]"></i>
                                Личный кабинет
                            </a>

                            <div class="my-1 border-t border-[#1F2636]"></div>

                            <button type="button"
                                    @click="shopLogout()"
                                    class="w-full flex items-center gap-3 px-4 py-2.5 text-sm font-medium text-slate-300 hover:bg-red-500/10 hover:text-red-400 transition">
                                <i class="fas fa-sign-out-alt w-4 text-center"></i>
                                Выйти
                            </button>
                        </div>
                    </div>
                @else
    <button type="button"
            id="shop-login-trigger"
            class="inline-flex items-center gap-2 px-4 md:px-5 py-2.5 rounded-xl bg-brand text-white text-sm font-bold hover:bg-brand-hover hover:shadow-lg hover:shadow-brand/30 transition-all">
        <i class="fas fa-user text-xs"></i>
        <span>Войти</span>
    </button>
@endauth
            </div>

        </div>
    </header>

    {{-- H2365: site-wide free-intro / trial next-date CTA (NextIntroSession) --}}
    @unless(request()->routeIs('beginner-pilot.show'))
        @include('shop.partials.free-intro-banner')
    @endunless

    {{-- ═══════════════ КОНТЕНТ ═══════════════ --}}
    <main class="flex-1">
        @yield('content')
    </main>

    {{-- ═══════════════ ФУТЕР ═══════════════ --}}
    <footer class="mt-auto bg-[#060810] border-t border-[#1F2636] py-10">
        <div class="container mx-auto px-4"
             x-data="{
                 openDoc: false, docTitle: '', docUrl: '',
                 viewDocument(title, url) {
                     this.docTitle = title;
                     this.docUrl = url;
                     this.openDoc = true;
                 }
             }">

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 items-center text-center md:text-left">

                <div class="flex flex-col items-center md:items-start gap-3">
                    <img src="{{ asset('images/logo.png') }}" alt="" class="h-10 w-auto opacity-80">
                    <p class="text-xs text-slate-500 max-w-xs">
                        Глубокое изучение санскрита в традиции живых учителей.
                    </p>
                </div>

                <div class="flex flex-col items-center gap-3 text-sm">
                    <div class="flex flex-wrap justify-center items-center gap-x-4 gap-y-2 text-[13px] md:text-sm font-medium">
                        @include('partials.footer-docs', ['linkClass' => 'text-slate-400 hover:text-brand transition-colors'])
                        <a href="{{ route('hub.sanskritorium') }}" class="text-slate-400 hover:text-brand transition-colors">Транслитерация</a>
                        {{-- H5184 N10: trust-moat — «проверка человек, а не автопроверка» --}}
                        <a href="{{ route('trust-moat') }}" class="text-slate-400 hover:text-brand transition-colors">Почему проверяет человек</a>
                    </div>
                    <p class="text-xs text-slate-600 mt-2">
                        &copy; {{ date('Y') }} Все права защищены
                    </p>
                    @include('partials.legal-requisites', ['class' => 'text-[12px] text-slate-600 mt-1'])
                </div>

                <div class="flex items-center justify-center md:justify-end gap-2">
                    @php
                        $socials = array_filter([
                            ['url' => config('social.vk'),       'icon' => 'fab fa-vk',             'hover' => 'hover:bg-[#0077FF]'],
                            ['url' => config('social.telegram'), 'icon' => 'fab fa-telegram-plane', 'hover' => 'hover:bg-[#229ED9]'],
                            ['url' => config('social.website'),  'icon' => 'fas fa-globe',          'hover' => 'hover:bg-brand'],
                        ], fn ($s) => !empty($s['url']));
                    @endphp

                    @foreach($socials as $s)
                        <a href="{{ $s['url'] }}" target="_blank" rel="noopener noreferrer"
                           class="w-10 h-10 flex items-center justify-center rounded-xl bg-[#111622] border border-[#1F2636] text-slate-400 {{ $s['hover'] }} hover:text-white hover:border-transparent transition-all">
                            <i class="{{ $s['icon'] }}"></i>
                        </a>
                    @endforeach
                </div>
            </div>

            {{-- Модалка просмотра PDF (оферта/политика) --}}
            <div x-show="openDoc" x-cloak
                 class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-black/80 backdrop-blur-sm"
                 @click.self="openDoc = false"
                 @keydown.escape.window="openDoc = false">
                <div class="bg-white rounded-2xl shadow-2xl w-full max-w-4xl h-[85vh] flex flex-col overflow-hidden">
                    <div class="flex items-center justify-between px-5 py-3 border-b border-gray-200">
                        <h3 class="text-base font-bold text-gray-900" x-text="docTitle"></h3>
                        <button @click="openDoc = false" class="w-8 h-8 flex items-center justify-center rounded-lg hover:bg-gray-100 transition-colors">
                            <i class="fas fa-times text-gray-500"></i>
                        </button>
                    </div>
                    <iframe :src="docUrl" class="flex-1 w-full" frameborder="0"></iframe>
                </div>
            </div>
        </div>
    </footer>

    {{-- ═══════════════ МОДАЛКА ЛОГИНА + AJAX LOGOUT ═══════════════ --}}
    @include('partials.csrf-token-refresh')
    @include('partials.shop-login-modal')

<script>
    document.addEventListener('DOMContentLoaded', function () {
        var trigger = document.getElementById('shop-login-trigger');
        if (trigger) {
            trigger.addEventListener('click', function (e) {
                e.preventDefault();
                window.dispatchEvent(new CustomEvent('open-shop-login'));
            });
        }
    });

    @auth
    function shopLogout() {
        fetch(@json(route('shop.logout')), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        }).finally(function () { window.location.reload(); });
    }
    @endauth
</script>

    @stack('scripts')

    @livewireScripts

    {{-- Голосование ждуна без перезагрузки страницы: делегированный submit для
         форм [data-waitlist-submit] на всех витринных страницах (каталог,
         страница курса, /online/zhdun, страница преподавателя). --}}
    @include('shop.partials.waitlist-vote-script')

    @include('partials.cookie-consent')
    {{-- На пути записи в мини-курс попап рассылки не конкурирует с записью. --}}
    @unless(config('features.mini_course_quick_enroll') && (request()->routeIs('mini-course.*') || request()->is('k/'.config('mini_courses.slug'))))
        @include('partials.newsletter-subscribe-popup')
    @endunless
</body>
</html>
