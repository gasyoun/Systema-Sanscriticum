@extends('layouts.student')

@section('title', 'Бюлер по урокам')
@section('header', 'Бюлер по урокам')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 pb-12 space-y-6">
    @if (! $canView)
        {{-- H8849: гость/подписчик без права видят тизер с CTA на /klub, не 403-простыню --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 space-y-4">
            <h2 class="text-lg font-semibold text-gray-900">Конкорданс и гиды Бюлера — 48 уроков</h2>
            <p class="text-sm text-gray-600">
                Письменные материалы поурочного курса: конкорданс каждого урока
                (Бюлер × Кочергина × Кнауэр × Зализняк-1978 × Уитни × SANGRAM)
                и гиды-разборы. Входят в клубную подписку.
            </p>
            <p class="text-sm text-gray-600">
                Открыты публично первые пять уроков
                (<a href="{{ route('student.concordance', ['lesson' => 'I']) }}" class="text-indigo-600 hover:underline">урок I</a> —
                <a href="{{ route('student.concordance', ['lesson' => 'V']) }}" class="text-indigo-600 hover:underline">урок V</a>);
                уроки 6–48 — только в кабинете по клубной подписке.
            </p>
            <div class="flex flex-col sm:flex-row gap-3">
                <a href="{{ route('membership.landing') }}"
                   class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700 text-center">
                    Клубная подписка — что входит и как оформить
                </a>
            </div>
        </div>
    @else
        <div class="bg-white rounded-xl border border-gray-200 p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm text-gray-600">
                    Lesson-first конкорданс Бюлера: {{ count($lessons) }} уроков, гидов-разборов — {{ $guideCount }}.
                    Материалы лежат в кабинете; публично — только уроки I–V.
                </p>
                <p class="text-xs text-gray-500 mt-1">
                    Полный поиск по всем грамматикам:
                    <a href="{{ route('student.concordance') }}" class="text-indigo-600 hover:underline font-medium">Конкорданс грамматик →</a>
                </p>
            </div>
        </div>

        @forelse($lessons as $lesson)
            <section class="bg-white rounded-xl border border-gray-200 p-5 space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-baseline sm:justify-between gap-2 border-b border-gray-100 pb-3">
                    <h2 class="text-base font-semibold text-gray-900">
                        Урок {{ $lesson['roman'] }}. {{ $lesson['title'] }}
                    </h2>
                    <span class="text-xs text-gray-500 whitespace-nowrap">
                        тем: {{ $lesson['topics'] }} · утверждений: {{ $lesson['claims'] }}
                    </span>
                </div>

                <div class="flex flex-wrap gap-3 text-sm">
                    <a href="{{ $lesson['concordance_url'] }}"
                       class="text-indigo-600 hover:underline font-medium">
                        Конкорданс урока →
                    </a>
                    @if ($lesson['guide'] !== null)
                        <span class="text-gray-400">·</span>
                        <span class="text-gray-600 font-medium">Гид-разбор ниже</span>
                    @else
                        <span class="text-gray-400">·</span>
                        <span class="text-gray-400 text-xs">гид-разбор готовится — появится в кабинете</span>
                    @endif
                </div>

                @if ($lesson['guide'] !== null)
                    <details class="rounded-lg bg-stone-50 border border-stone-200 p-4">
                        <summary class="cursor-pointer font-medium text-gray-900">
                            {{ $lesson['guide']['title'] ?? ('Гид: урок '.$lesson['roman']) }}
                        </summary>
                        <div class="prose prose-sm max-w-none mt-3 text-gray-700">{!! $lesson['guide']['html'] !!}</div>
                    </details>
                @endif
            </section>
        @empty
            <div class="bg-white rounded-xl border border-gray-200 p-5 text-sm text-gray-500">
                Материалы уроков ещё не доставлены в кабинет.
            </div>
        @endforelse
    @endif
</div>
@endsection
