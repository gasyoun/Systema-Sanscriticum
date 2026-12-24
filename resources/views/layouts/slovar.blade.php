<!DOCTYPE html>
<html lang="ru" class="motion-safe:scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>{{ \App\Support\SeoTitle::render($__env->yieldContent('title', 'Словарь санскрита')) }}</title>
    <meta name="description" content="@yield('meta_description', 'Санскритско-русские словарные статьи: деванагари, IAST, кириллическая транслитерация и перевод.')">

    {{-- Wave 0 (SEO P2 / H204): страницы словаря по умолчанию noindex,follow —
         индексация включается отдельной волной после решения по тонкому контенту. --}}
    <meta name="robots" content="@yield('robots', 'noindex, follow')">
    <link rel="canonical" href="@yield('canonical', url()->current())">

    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=2">
    {{-- H6211 Low-1: PNG 512 + apple-touch + публичный манифест (иконка в мобильной выдаче) --}}
    <link rel="icon" type="image/png" sizes="512x512" href="{{ asset('images/icon-512.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/icon-180.png') }}">
    <link rel="manifest" href="{{ asset('manifest-site.webmanifest') }}">

    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Общество ревнителей санскрита">
    <meta property="og:locale" content="ru_RU">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:title" content="@yield('og_title', 'Словарь санскрита')">
    <meta property="og:description" content="@yield('meta_description', 'Санскритско-русские словарные статьи.')">
    <meta property="og:image" content="{{ asset('images/logo.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">

    @vite('resources/css/fonts.css')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- H7590 — лоадер поиска в шапке. Alpine на словарных страницах нет:
         бокс деградирует до GET-формы /poisk (редирект на path-style). --}}
    @vite('resources/js/global-search.js')

    @stack('head')

    <style>
        body { font-family: 'Montserrat', sans-serif; }
        .deva { font-family: 'Noto Serif Devanagari', 'Montserrat', serif; }
        .slovar-skip {
            position: fixed;
            top: 0.75rem;
            left: 0.75rem;
            z-index: 100;
            padding: 0.5rem 0.75rem;
            border-radius: 0.5rem;
            background: #fff;
            color: #111827;
            font-weight: 700;
            transform: translateY(calc(-100% - 1rem));
        }
        .slovar-skip:focus {
            transform: none;
            outline: 2px solid #38bdf8;
            outline-offset: 2px;
        }
        #slovar-content { scroll-margin-top: 5rem; }
    </style>
</head>
<body class="bg-gray-900 text-white min-h-screen relative overflow-x-hidden pb-20">

    <a class="slovar-skip" href="#slovar-content">К содержанию</a>
    <x-public-header variant="dark" />

    <main id="slovar-content" tabindex="-1" class="container mx-auto px-4 relative z-10 max-w-5xl pt-10 md:pt-14">
        @yield('content')
    </main>

    <footer class="mt-20 pt-10 border-t border-gray-800 text-center flex flex-col items-center container mx-auto px-4 max-w-5xl">
        <div class="mt-2 flex flex-wrap justify-center items-center gap-x-4 gap-y-2 text-[13px] md:text-sm font-medium">
            @include('partials.footer-docs', ['linkClass' => 'text-gray-400 hover:text-brand transition-colors'])
            <a href="{{ route('hub.sanskritorium') }}" class="text-gray-400 hover:text-brand transition-colors">Транслитерация</a>
        </div>
        <p class="mt-6 text-sm text-gray-600">
            &copy; {{ date('Y') }} Общество ревнителей санскрита. Все права защищены.
        </p>
        @include('partials.legal-requisites', ['class' => 'mt-3 text-center text-[12px] text-gray-600'])
    </footer>

    @include('partials.cookie-consent')
</body>
</html>
