@extends('layouts.student')

@section('title', 'Методички')
@section('header', 'Методички к грамматикам')

@section('content')
<div class="max-w-4xl mx-auto px-4 sm:px-6 pb-12 space-y-6">
    <form method="GET" action="{{ route('student.metodichki') }}" class="bg-white rounded-xl border border-gray-200 p-4 flex gap-3">
        <input
            type="text"
            name="q"
            value="{{ $q }}"
            placeholder="Поиск по методичкам (Бюлер, Кочергина, Апте)..."
            class="flex-1 rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
        />
        <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">
            Найти
        </button>
    </form>

    @forelse($grouped as $bookLabel => $items)
        <section class="bg-white rounded-xl border border-gray-200 p-5 space-y-3">
            <h2 class="text-base font-semibold text-gray-900">{{ $bookLabel }}</h2>
            <ul class="divide-y divide-gray-100">
                @foreach($items as $item)
                    <li class="py-2.5 flex items-center justify-between gap-4">
                        <a href="{{ route('student.metodichki.show', ['slug' => $item['slug']]) }}" class="text-sm font-medium text-indigo-700 hover:underline">
                            {{ $item['title'] }}
                        </a>
                        <span class="text-xs font-mono text-gray-400 shrink-0">{{ $item['filename'] }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <div class="bg-white rounded-xl border border-gray-200 p-6 text-sm text-gray-600">
            Ничего не найдено.
        </div>
    @endforelse
</div>
@endsection
