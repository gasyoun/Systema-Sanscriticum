@extends('layouts.student')

@section('title', 'Конкорданс грамматик')
@section('header', 'Конкорданс грамматик')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 pb-12 space-y-6">
    <div class="bg-white rounded-xl border border-gray-200 p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <p class="text-sm text-gray-600">
                Поурочный конкорданс Бюлера (48 уроков) × Кочергина × Кнауэр × Зализняк-1978 × Уитни × SANGRAM.
            </p>
            <p class="text-xs text-gray-500 mt-1">
                Тренажёры корпуса DCS (глагол, имя, пассаж):
                <a href="{{ route('student.visualdcs.hub') }}" class="text-indigo-600 hover:underline font-medium">открыть VisualDCS →</a>
            </p>
            @if(auth()->check() && app(\App\Services\Membership\ClubEntitlement::class)->allows(auth()->user(), 'lesson_first_concordance'))
            <p class="text-xs text-gray-500 mt-1">
                Те же правила — поурочными разборами с гидом-маршрутом:
                <a href="{{ route('student.lesson-first') }}" class="text-indigo-600 hover:underline font-medium">поурочные разборы Бюлера →</a>
            </p>
            @endif
        </div>
    </div>

    <form method="GET" action="{{ route('student.concordance') }}" class="bg-white rounded-xl border border-gray-200 p-4 flex flex-col sm:flex-row gap-3">
        <input
            type="text"
            name="q"
            value="{{ $q }}"
            placeholder="Поиск по теме, правилу, автору или локусу..."
            class="flex-1 rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
        />
        <select name="lesson" class="rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
            <option value="">Все уроки ({{ count($allLessons) }})</option>
            @foreach($allLessons as $opt)
                <option value="{{ $opt['lesson'] }}" @selected($selectedLesson === $opt['lesson'])>
                    Урок {{ $opt['lesson'] }} — {{ \Illuminate\Support\Str::limit($opt['title'], 55) }}
                </option>
            @endforeach
        </select>
        <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">
            Найти
        </button>
    </form>

    @forelse($lessons as $lesson)
        <section class="bg-white rounded-xl border border-gray-200 p-5 space-y-4">
            <div class="border-b border-gray-100 pb-3">
                <h2 class="text-lg font-semibold text-gray-900">Урок {{ $lesson['lesson'] }}. {{ $lesson['title'] }}</h2>
                @if(! empty($lesson['mdx']))
                    <p class="text-xs text-gray-500 mt-1">{{ $lesson['mdx'] }}</p>
                @endif
            </div>

            @foreach($lesson['topics'] as $topic)
                <div class="rounded-lg bg-stone-50 border border-stone-200 p-4 space-y-2">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="font-medium text-gray-900">{{ $topic['title'] }}</h3>
                        <span class="text-xs font-mono text-gray-500">{{ $topic['key'] }}</span>
                    </div>
                    @if(! empty($topic['buhler_locus']))
                        <p class="text-xs text-gray-600"><strong>Бюлер:</strong> {{ $topic['buhler_locus'] }}</p>
                    @endif

                    @if(! empty($topic['spots']))
                        <div class="pt-1">
                            <div class="text-xs font-semibold text-gray-700 mb-1">Параллельные места в грамматиках:</div>
                            <ul class="text-xs text-gray-700 space-y-1 list-disc list-inside">
                                @foreach($topic['spots'] as $locus => $quote)
                                    <li><span class="font-mono text-indigo-700">{{ $locus }}</span>: {{ $quote }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if(! empty($topic['exceptions']))
                        <div class="pt-2 border-t border-stone-200 text-xs text-gray-700 space-y-1">
                            @if(! empty($topic['exceptions']['verdict']))
                                <div><strong>Исключения ({{ $topic['exceptions']['verdict'] }})</strong></div>
                            @endif
                            @foreach(['buhler' => 'Бюлер', 'whitney' => 'Уитни', 'zalizniak-1978' => 'Зализняк-1978', 'kochergina' => 'Кочергина'] as $k => $label)
                                @if(! empty($topic['exceptions'][$k]))
                                    <div><strong>{{ $label }}:</strong> {{ $topic['exceptions'][$k] }}</div>
                                @endif
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </section>
    @empty
        <div class="bg-white rounded-xl border border-gray-200 p-6 text-sm text-gray-600">
            По вашему запросу тем не найдено.
        </div>
    @endforelse
</div>
@endsection
