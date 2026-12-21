@extends('layouts.shop')

@php
    // SEO-META-1: category facet pages are self-canonical and indexable, so they need
    // their own title/description/H1 instead of reusing the catalog's.
    $categoryName = trim((string) ($category->name ?? ''));
    $catalogTitle = $categoryName !== ''
        ? 'Курсы санскрита: '.$categoryName
        : 'Курсы санскрита онлайн';
    $catalogDescription = $categoryName !== ''
        ? 'Курсы санскрита и хинди по направлению «'.$categoryName.'»: живые группы и записи, программа и преподаватели. От первых букв до чтения текстов.'
        : 'Каталог курсов санскрита и хинди: живые группы и записи. От первой буквы до чтения текстов.';
@endphp

@section('title', $catalogTitle)
@section('meta_description', $catalogDescription)

@push('head')
    <link rel="canonical" href="{{ url($canonicalPath) }}">

    {{-- Хлебные крошки: каталог и его категории — коммерческие точки входа. --}}
    @include('partials.schema-breadcrumbs', ['crumbs' => array_values(array_filter([
        ['name' => 'Главная', 'url' => url('/')],
        ['name' => 'Курсы', 'url' => url('/online')],
        $categoryName !== '' ? ['name' => $categoryName] : null,
    ]))])
    <meta name="robots" content="{{ $indexable ? 'index, follow' : 'noindex, follow' }}">
@endpush

@section('content')
<div class="min-h-screen bg-[#0A0D14] text-white py-16 lg:py-24 relative overflow-hidden font-sans">

    {{--  — «Спасибо, ваш голос учтён!» после голосования на карточке каталога. --}}
    @include('shop.partials.waitlist-voted-toast')

    <div class="absolute top-0 left-1/4 w-96 h-96 bg-brand/10 rounded-full blur-[120px] pointer-events-none"></div>
    <div class="absolute bottom-1/4 right-0 w-[500px] h-[500px] bg-indigo-500/10 rounded-full blur-[150px] pointer-events-none"></div>

    <div class="max-w-[1600px] mx-auto px-4 sm:px-6 lg:px-12 relative z-10">
        <div class="text-center mb-10">
            <h1 class="text-4xl md:text-5xl lg:text-6xl font-extrabold text-white tracking-tight mb-6 wrap-break-word">
                {{ $categoryName !== '' ? 'Курсы санскрита: '.$categoryName : 'Курсы санскрита и хинди онлайн' }}
            </h1>
            {{-- Подзаголовок — ориентация, не лозунг (H1868): что здесь есть и
                 куда идти новичку, вместо «выберите курс» перед стеной карточек. --}}
            <p class="text-lg md:text-xl text-slate-400 max-w-3xl mx-auto leading-relaxed mb-6">
                От первых букв с нуля до чтения текстов в оригинале.
                Если вы здесь впервые, ниже — короткие ответы на вопросы, с которых обычно начинают.
            </p>

            <div class="flex flex-wrap justify-center gap-3">
                {{-- Вход для новичка (H323, beginner on-ramp) --}}
                <a href="{{ route('shop.start') }}"
                   class="inline-flex items-center gap-2 px-6 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 hover:bg-[#38BDF8]/5 text-[#38BDF8] text-sm font-bold rounded-xl transition-all">
                    <i class="fas fa-compass"></i>
                    Не знаете, с чего начать?
                </a>
                {{-- H2764 / R18: путь из трех направлений, не стена потоков --}}
                <a href="{{ route('shop.pathway') }}"
                   class="inline-flex items-center gap-2 px-6 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 hover:bg-[#38BDF8]/5 text-[#38BDF8] text-sm font-bold rounded-xl transition-all">
                    <i class="fas fa-route"></i>
                    Три направления
                </a>
                {{-- Клуб записей (H2645) — виден только при включенном контуре H2644 --}}
                @if(config('features.club_membership'))
                <a href="{{ route('membership.landing') }}"
                   class="inline-flex items-center gap-2 px-6 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 hover:bg-[#38BDF8]/5 text-[#38BDF8] text-sm font-bold rounded-xl transition-all">
                    <i class="fas fa-box-archive"></i>
                    Клуб: вся библиотека записей
                </a>
                @endif
                {{-- Лесенка цен (H1293): общесайтовые цены видны с первого экрана --}}
                <a href="#ceny"
                   class="inline-flex items-center gap-2 px-6 py-3 bg-[#141A28] border border-[#1F2636] hover:border-brand/60 hover:bg-brand/5 text-brand text-sm font-bold rounded-xl transition-all">
                    <i class="fas fa-ruble-sign"></i>
                    Как устроены цены
                </a>
            </div>

            {{-- H5184 N08: slim-строка к определителю уровня. Гейт — тот же
                 флаг, что и на самих маршрутах /rung-placement (404 при OFF),
                 чтобы ссылка не вела в тупик. --}}
            @if(config('features.f2_placement_quiz'))
            <p class="mt-5 text-sm text-slate-400">
                Не знаете, с чего начать?
                <a href="{{ route('placement.quiz.show') }}"
                   class="text-[#38BDF8] font-bold underline-offset-2 hover:underline">
                    Пройдите определитель уровня →
                </a>
            </p>
            @endif
        </div>

        {{-- Полоса доверия (H323, social proof) --}}
        @include('shop.partials.trust-strip')

        {{-- Первые вопросы новичка (H1868, custdev-обоснованная ориентация) --}}
        @include('shop.partials.first-questions')

        {{-- H8473: НСПК → сертификаты Минцифры (19-11-2026); подсказка до ухода
             с витрины на платёжную страницу Точки — там браузер без сертификатов
             уже падает, помочь на месте сбоя нельзя. --}}
        @include('partials.card-cert-banner')

        @livewire('shop.course-catalog', [
            'initialCategoryIds' => $initialCategoryIds,
            'initialTeacherId' => $initialTeacherId,
            'initialFormat' => $initialFormat,
            'initialLevel' => $initialLevel,
            'initialSearch' => $initialSearch,
        ])

        {{-- H5134 — JS сердечка «Избранное» (флаг OFF — пусто) --}}
        @include('shop.partials.favorites-script')

        {{-- Лесенка цен с позиционированием (H1293) --}}
        @include('shop.partials.price-ladder-narrative', ['ladder' => $ladder])

        {{-- Общесайтовые отзывы (H323, social proof) --}}
        @include('shop.partials.featured-testimonials', ['testimonials' => $featuredTestimonials])

        {{-- Лид-форма (самогейтится по фича-флагу newsletter_subscribe) --}}
        <div class="mt-16 flex justify-center">
            <x-newsletter-subscribe
                title="Пока просто присматриваетесь?"
                blurb="Оставьте email — пришлем бесплатные материалы для первого шага и заведем личный кабинет." />
        </div>
    </div>

    @include('partials.deposit-modal', ['deposit' => $deposit])
</div>
@endsection
