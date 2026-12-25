@extends('layouts.student')

@section('title', 'Тема → уроки — обратный указатель разборов Бюлера')
@section('header', 'Тема → уроки')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 pb-12 space-y-6">
    <div class="bg-white rounded-xl border border-gray-200 p-5 space-y-2">
        <p class="text-sm text-gray-600">
            Обратный указатель поурочных разборов Бюлера ({{ $totalLessons }} уроков): где ещё тренируется каждая тема.
            Выберите урок, чтобы открыть его разбор. Ссылки открываются внутри личного кабинета.
        </p>
        <p class="text-xs text-gray-500">
            <a href="{{ route('student.lesson-first') }}" class="text-indigo-600 hover:underline">← к поурочным разборам</a>
        </p>
    </div>

    <form method="GET" action="{{ route('student.lesson-first-topics') }}" class="bg-white rounded-xl border border-gray-200 p-4 flex flex-col sm:flex-row sm:items-end gap-3">
        <div class="min-w-0 flex-1">
            <label for="lesson-first-topic-search" class="block mb-1 text-sm font-medium text-gray-700">Поиск по теме</label>
            <input
                id="lesson-first-topic-search"
                type="text"
                name="q"
                value="{{ $q }}"
                class="w-full rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
            />
        </div>
        <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">
            Найти
        </button>
    </form>

    @foreach($topics as $topic)
        <section class="bg-white rounded-xl border border-gray-200 p-4 space-y-2">
            <h2 class="font-medium text-gray-900">{{ $topic['title'] }}</h2>
            <div class="text-xs text-gray-400 font-mono">{{ $topic['key'] }}</div>
            <div class="flex flex-wrap gap-1.5 pt-1">
                @foreach($topic['lessons'] as $s)
                    <a href="{{ route('student.lesson-first', ['lesson' => $s['lesson']]) }}#{{ \App\Support\LessonFirstTopicAnchor::id((string) $s['lesson'], (string) $topic['key']) }}"
                       class="inline-block bg-stone-50 border border-stone-300 rounded px-2 py-1 text-xs text-indigo-700 hover:bg-indigo-50"
                       title="{{ $s['title'] }}">
                        Урок {{ $s['lesson'] }}
                    </a>
                @endforeach
            </div>
        </section>
    @endforeach
    @if(empty($topics))
        <div class="bg-white rounded-xl border border-gray-200 p-6 text-sm text-gray-600">
            По вашему запросу тем не найдено.
        </div>
    @endif
</div>
@endsection
