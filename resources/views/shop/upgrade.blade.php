@extends('layouts.student')

@section('title', 'Подписка на кабинет')
@section('header', 'Подписка на кабинет')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 pb-12 font-nunito">

    <div class="mb-8 mt-6">
        <h2 class="text-3xl md:text-4xl font-extrabold text-[#101010] tracking-tight mb-3">
            @if($from === 'library')
                Библиотека входит в «{{ $labels['basic'] }}»
            @elseif($from === 'exercises')
                Тренажёры входят в «{{ $labels['basic'] }}»
            @else
                Эта страница входит в подписку
            @endif
        </h2>
        <p class="text-gray-600 text-lg max-w-3xl">
            С 1 декабря 2026 библиотека записей и стандартные упражнения входят в подписку
            «{{ $labels['basic'] }}» — {{ number_format((float) $basicPrice, 0, '.', ' ') }} ₽/мес.
            Всё, что вы купили раньше, остаётся вашим: записи оплаченных курсов и уроки
            открываются как обычно.
        </p>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
        <div class="bg-white rounded-2xl p-6 border border-black/5 shadow-sm flex flex-col">
            <p class="text-[11px] font-black uppercase tracking-widest text-gray-400 mb-1">{{ $labels['basic'] }}</p>
            <h3 class="text-xl font-extrabold text-[#101010] mb-2">{{ $labels['basic'] }}</h3>
            <div class="flex items-baseline gap-1.5 mb-4">
                <span class="text-3xl font-extrabold text-[#101010] tabular-nums">{{ number_format((float) $basicPrice, 0, '.', ' ') }}</span>
                <span class="text-gray-500 font-bold text-sm">₽/мес</span>
            </div>
            <ul class="space-y-2 text-sm text-gray-700 mb-6">
                <li>Библиотека записей</li>
                <li>Стандартные упражнения</li>
                <li>Улучшенный кабинет и льготы</li>
            </ul>
            <div class="mt-auto">
                @if($basicTariff && $basicTariff->is_active)
                    <a href="{{ route('checkout.show', $basicTariff) }}"
                       class="flex items-center justify-center w-full px-4 py-3 bg-[#101010] text-white text-sm font-bold rounded-xl hover:bg-black transition">
                        Оформить «{{ $labels['basic'] }}»
                    </a>
                @else
                    <span class="flex items-center justify-center w-full px-4 py-3 bg-gray-100 text-gray-400 text-sm font-bold rounded-xl">
                        Скоро в продаже
                    </span>
                @endif
            </div>
        </div>

        <div class="bg-white rounded-2xl p-6 border border-black/5 shadow-sm flex flex-col">
            <p class="text-[11px] font-black uppercase tracking-widest text-gray-400 mb-1">{{ $labels['club'] }}</p>
            <h3 class="text-xl font-extrabold text-[#101010] mb-2">{{ $labels['club'] }}</h3>
            <div class="flex items-baseline gap-1.5 mb-4">
                <span class="text-3xl font-extrabold text-[#101010] tabular-nums">{{ number_format((float) $clubPrice, 0, '.', ' ') }}</span>
                <span class="text-gray-500 font-bold text-sm">₽/мес</span>
            </div>
            <ul class="space-y-2 text-sm text-gray-700 mb-6">
                <li>Всё из «{{ $labels['basic'] }}»</li>
                <li>Архив записей целиком</li>
                <li>Расширенные инструменты и ИИ-ответы</li>
            </ul>
            <div class="mt-auto">
                @if($clubTariff && $clubTariff->is_active && $clubSalesEnabled)
                    <a href="{{ route('checkout.show', $clubTariff) }}"
                       class="flex items-center justify-center w-full px-4 py-3 bg-white border border-black/10 text-[#101010] text-sm font-bold rounded-xl hover:border-black/30 transition">
                        Оформить «{{ $labels['club'] }}»
                    </a>
                @else
                    <span class="flex items-center justify-center w-full px-4 py-3 bg-gray-100 text-gray-400 text-sm font-bold rounded-xl">
                        {{ $clubSalesEnabled ? 'Скоро в продаже' : 'Продажа временно приостановлена' }}
                    </span>
                @endif
            </div>
        </div>
    </div>

    <p class="mt-6 text-sm text-gray-500">
        Проверка домашних заданий и время куратора в подписку не входят — они оплачиваются отдельно.
        <a href="{{ route('membership.landing') }}" class="text-brand font-bold hover:underline">Все уровни и сравнение</a>
    </p>
</div>
@endsection
