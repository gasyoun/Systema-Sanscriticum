@extends('layouts.articles')

@section('title', 'Зализняк. Конспект грамматических сведений — читать онлайн')
@section('meta_description', 'А. А. Зализняк. «Санскрит: конспект грамматических сведений»: читаемая веб-версия с оглавлением-якорями и PDF/DOCX/MDX для печати и читалок.')
@section('og_title', 'Зализняк. Санскрит: конспект грамматических сведений')
@section('og_description', 'Читаемая веб-версия с прямыми ссылками на разделы; проверенный PDF (22 страницы) для печати.')

@push('head')
    <link rel="canonical" href="{{ url('/materialy/zalizniak') }}">
    <style>
        @font-face {
            font-family: 'LinLibertine G';
            src: url('{{ asset('materialy-assets/zalizniak/LinLibertine_R_G.ttf') }}') format('truetype');
            font-weight: normal;
            font-style: normal;
            font-display: swap;
        }
        @font-face {
            font-family: 'LinLibertine G';
            src: url('{{ asset('materialy-assets/zalizniak/LinLibertine_RI_G.ttf') }}') format('truetype');
            font-weight: normal;
            font-style: italic;
            font-display: swap;
        }
        .zal-reader {
            font-family: 'LinLibertine G', 'Linux Libertine G', Georgia, serif;
            font-size: 1.05rem;
            line-height: 1.65;
        }
        .zal-reader h3 {
            font-size: 1.3rem;
            font-weight: bold;
            margin: 2rem 0 .75rem;
            scroll-margin-top: 5rem;
        }
        .zal-reader p { margin: .5rem 0; }
        .zal-reader table { border-collapse: collapse; margin: 1rem 0; width: 100%; }
        .zal-reader td, .zal-reader th { border: 1px solid #d1d5db; padding: .35rem .6rem; }
        .zal-reader section[id] { scroll-margin-top: 5rem; }
    </style>
@endpush

@section('content')
<main class="container mx-auto px-4 max-w-4xl py-10 md:py-14 font-nunito">

    <nav class="mb-6 text-sm text-gray-500">
        <a href="{{ url('/') }}" class="hover:text-brand transition-colors">Главная</a>
        <span class="mx-2 text-gray-300">/</span>
        <a href="{{ route('materialy.index') }}" class="hover:text-brand transition-colors">Материалы</a>
        <span class="mx-2 text-gray-300">/</span>
        <span class="text-gray-700">Зализняк: конспект</span>
    </nav>

    <h1 class="text-3xl md:text-4xl font-bold mb-2">
        А. А. Зализняк. Санскрит: конспект грамматических сведений
    </h1>

    <div class="rounded-xl bg-gray-50 border border-gray-200 p-4 my-4 text-sm">
        <span class="font-semibold">Скачать:</span>
        @foreach ($material['files'] as $f)
            @if (! empty($f['route']))
                <a href="{{ route($f['route']) }}" class="text-brand hover:underline">{{ $f['label'] }}</a>
            @else
                <a href="{{ asset($f['path']) }}" class="text-brand hover:underline">{{ $f['label'] }}</a>
            @endif
            <span class="text-gray-400">({{ $f['format'] }})</span>@if (! $loop->last) · @endif
        @endforeach
        <p class="text-xs text-gray-400 mt-1">{{ $material['version_note'] }}</p>
    </div>

    <div class="rounded-xl bg-orange-50 border border-orange-200 p-4 my-4 text-sm text-gray-700">
        <strong>О специальных знаках.</strong> Издание набрано авторскими
        типографскими шрифтами; часть служебных типографских знаков (метки корней
        и ступеней чередования, ≈230 знаков) в веб-версии может отображаться как
        пустой знак ⬚ — точный вид см. в PDF или DOCX. Текст при этом не
        искажается: это метки исходной вёрстки, не буквы.
    </div>

    <nav class="rounded-xl border border-gray-200 bg-white p-4 my-6 text-sm">
        <h2 class="font-bold mb-2">Оглавление</h2>
        <div class="grid md:grid-cols-2 gap-x-6">
            <ul class="space-y-1">
                @foreach ($toc['sections'] ?? [] as $e)
                    <li><a href="#{{ $e['anchor'] }}" class="text-brand hover:underline">{{ $e['title'] }}</a></li>
                @endforeach
            </ul>
            <ul class="space-y-1 text-gray-600 mt-2 md:mt-0">
                @foreach ($toc['rules'] ?? [] as $e)
                    <li><a href="#{{ $e['anchor'] }}" class="hover:underline">{{ $e['title'] }}</a></li>
                @endforeach
            </ul>
        </div>
    </nav>

    <article class="zal-reader">
        {!! $html !!}
    </article>

    <nav class="mt-10 text-sm">
        <a href="{{ route('materialy.index') }}" class="text-brand hover:underline">← Все наборы материалов</a>
    </nav>

</main>
@endsection
