@extends('layouts.student')

@section('title', 'Тренажеры VisualDCS')
@section('header', 'Тренажеры VisualDCS')

@section('content')
<div class="max-w-3xl mx-auto px-4 sm:px-6 pb-12">
    {{-- H2869: фон кабинета кремовый (#F4F1EA) — gray-500 прямо на нем дает
         4.2:1 < AA 4.5:1; в белых карточках gray-500 остается (4.8:1). --}}
    <p class="text-sm text-gray-600 mb-6">
        Три независимых тренажера по корпусу DCS: глагол, имя, пассаж.
        @if(($state ?? '') === 'preview' || ($state ?? '') === 'unpaid')
            Сейчас открыт публичный просмотр частотных единиц.
        @elseif(($state ?? '') === 'expired')
            Полный доступ истек — доступен только просмотр.
        @endif
    </p>

    @if(empty($surfaces))
        <p class="text-sm text-gray-600">Тренажеры выключены.</p>
    @else
        <ul class="space-y-3">
            @foreach($surfaces as $surface => $pack)
                <li>
                    <a href="{{ route('student.visualdcs.index', $surface) }}"
                       class="flex items-center justify-between gap-4 px-4 py-3 rounded-xl bg-white border border-gray-200 hover:border-brand focus:outline-none focus-visible:ring-2 focus-visible:ring-brand">
                        <span class="font-bold text-gray-900">{{ $surface === 'verb' ? 'Глагол' : ($surface === 'nominal' ? 'Имя' : 'Пассаж') }}</span>
                        <span class="text-sm text-gray-500">{{ $pack['count'] }} {{ \App\Support\Plural::ru($pack['count'], 'единица', 'единицы', 'единиц') }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
</div>
@endsection
