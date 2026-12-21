@extends('layouts.student')

@section('title', $doc['title'] ?? 'Методичка')
@section('header', $doc['book_label'] ?? 'Методичка')

@section('content')
<div class="max-w-4xl mx-auto px-4 sm:px-6 pb-12 space-y-4">
    <div>
        <a href="{{ route('student.metodichki') }}" class="text-sm text-indigo-600 hover:underline">← Все методички</a>
    </div>
    <article class="bg-white rounded-xl border border-gray-200 p-6 prose prose-stone max-w-none">
        {!! $html !!}
    </article>

    {{-- 21-12-2026 (H9222-следствие, MG «го»): мостик из методички в смежные сервисы.
         Бюлер-методичка → поурочные разборы (гейт lesson_first_concordance);
         все книги → Конкорданс грамматик (гейт grammar_concordance). Без права — молчим. --}}
    @php
        $methodichkaEntitlement = app(\App\Services\Membership\ClubEntitlement::class);
        $methodichkaUser = auth()->user();
        $showLessonFirst = $methodichkaUser && ($doc['book'] ?? null) === 'buhler'
            && $methodichkaEntitlement->allows($methodichkaUser, 'lesson_first_concordance');
        $showConcordance = $methodichkaUser
            && $methodichkaEntitlement->allows($methodichkaUser, 'grammar_concordance');
    @endphp
    @if ($showLessonFirst || $showConcordance)
        <div class="bg-white rounded-xl border border-gray-200 p-4 text-sm text-gray-600 space-y-1">
            @if ($showLessonFirst)
                <p>Эти же правила — поурочными разборами с гидом-маршрутом:
                    <a href="{{ route('student.lesson-first') }}" class="text-indigo-600 hover:underline font-medium">поурочные разборы Бюлера →</a>
                </p>
            @endif
            @if ($showConcordance)
                <p>Сводка по всем грамматикам:
                    <a href="{{ route('student.concordance') }}" class="text-indigo-600 hover:underline font-medium">Конкорданс грамматик →</a>
                </p>
            @endif
        </div>
    @endif
</div>
@endsection
