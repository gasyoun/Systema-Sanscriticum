@extends('layouts.articles')

@section('title', 'Материалы к курсу санскрита — наборы по этапам')
@section('meta_description', 'Открытые материалы к этапам курса санскрита: что выдавать, когда и зачем. Порядок чтения, прослушивания и тренировки с признаком готовности идти дальше.')
@section('og_title', 'Материалы к курсу санскрита — наборы по этапам')
@section('og_description', 'Открытые наборы материалов по этапам: сделать сейчас, для справки, по желанию.')

@push('head')
    <link rel="canonical" href="{{ url('/materialy') }}">
@endpush

@section('content')
<main class="container mx-auto px-4 max-w-3xl py-10 md:py-14 font-nunito">

    <nav class="mb-6 text-sm text-gray-500">
        <a href="{{ url('/') }}" class="hover:text-brand transition-colors">Главная</a>
        <span class="mx-2 text-gray-300">/</span>
        <span class="text-gray-700">Материалы</span>
    </nav>

    <h1 class="text-3xl md:text-4xl font-bold mb-3">Материалы к курсу: наборы по этапам</h1>

    <p class="text-gray-600 mb-2">
        К каждому этапу курса — свой набор материалов. Выдача по теме и готовности,
        а не по номеру занятия: переходите к набору, когда его тема у вас началась.
    </p>
    <p class="text-gray-500 text-sm mb-8">
        В каждом наборе три раздела — <strong>«сделать сейчас»</strong>,
        <strong>«для справки»</strong> и <strong>«по желанию»</strong> — порядок работы
        и признак готовности идти дальше.
    </p>

    <div class="space-y-4">
        @foreach ($bundles as $b)
            <a href="{{ route('materialy.show', $b['slug']) }}"
               class="block rounded-xl border border-gray-200 bg-white p-5 hover:border-brand hover:shadow-sm transition-colors">
                <div class="flex items-baseline justify-between gap-3">
                    <h2 class="text-lg font-bold text-gray-900">{{ $b['title'] }}</h2>
                    <span class="text-sm text-gray-400 shrink-0">→</span>
                </div>
                <p class="text-gray-600 text-sm mt-1">{{ $b['condition'] }}</p>
                @php
                    $nowCount = count($b['now'] ?? []);
                    $blockedCount = collect($b['now'] ?? [])->filter(
                        fn ($ref) => ($materials[$ref['material']]['status'] ?? '') === 'blocked'
                    )->count();
                @endphp
                <p class="text-gray-500 text-sm mt-2">
                    Сделать сейчас: {{ $nowCount - $blockedCount }} доступно@if ($blockedCount) · {{ $blockedCount }} ожидает источник @endif
                </p>
            </a>
        @endforeach
    </div>

    <section class="mt-10 rounded-xl bg-orange-50 border border-orange-200 p-5 text-sm text-gray-700">
        <h2 class="font-bold mb-1">Почему часть материалов «ожидает источник»?</h2>
        <p>
            Некоторые материалы исторически раздавались файлами и внешними ссылками
            (Skype, облачные папки). Пока файл не перенесён на платформу, пункт
            честно помечен как заблокированный — вместо нерабочей ссылки.
            Работа по восстановлению идёт.
        </p>
    </section>

</main>
@endsection
