@extends('layouts.student')

@section('title', 'Ещё')
@section('header', 'Ещё')

@section('content')
<div class="max-w-2xl mx-auto px-4 pb-12">
    @include('student.partials.flash-messages')

    @if(($miniContext ?? null) && session('mini.start_param'))
        <p class="text-sm text-gray-500 mb-4">
            Запуск с параметром: <code>{{ session('mini.start_param') }}</code>
        </p>
    @endif

    <div class="grid gap-2">
        <a href="{{ route('student.calendar') }}" class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white p-4 hover:bg-gray-50">
            <i class="fas fa-calendar-days text-brand"></i>
            <span class="font-semibold text-gray-800">Расписание</span>
        </a>
        <a href="{{ route('student.help') }}" class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white p-4 hover:bg-gray-50">
            <i class="fas fa-circle-question text-brand"></i>
            <span class="font-semibold text-gray-800">Как устроен кабинет</span>
        </a>
        <a href="{{ route('student.messages') }}" class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white p-4 hover:bg-gray-50">
            <i class="fas fa-envelope text-brand"></i>
            <span class="font-semibold text-gray-800">Сообщения</span>
        </a>
        <a href="{{ route('student.support.callback') }}" class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white p-4 hover:bg-gray-50">
            <i class="fas fa-headset text-brand"></i>
            <span class="font-semibold text-gray-800">Поддержка</span>
        </a>
        <a href="{{ url('/') }}" data-mini-external class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white p-4 hover:bg-gray-50">
            <i class="fas fa-globe text-brand"></i>
            <span class="font-semibold text-gray-800">Полная версия сайта</span>
        </a>
    </div>

    @if(($miniContext ?? null))
        <p class="mt-6 text-sm text-gray-500">
            Вы вошли через {{ $miniContext->platform->label() }}.
        </p>
    @endif

    <form method="POST" action="{{ route('mini.logout') }}" class="mt-4">
        @csrf
        <button type="submit" class="w-full rounded-xl border border-red-200 bg-white p-4 text-left text-red-600 font-semibold hover:bg-red-50">
            <i class="fas fa-right-from-bracket mr-2"></i>Выйти
        </button>
    </form>
</div>
@endsection
