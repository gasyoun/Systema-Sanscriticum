{{--
    H2168 — one reading pack of one cohort course.

    Reuses reading.partials.pack unchanged (the SAME reading_pack_v1 contract the
    public demo and the «Старт чтения» cabinet render). H2168 passed NO $srsAdd, so
    the page was read-only. H8792 keeps that the default: only the controller's
    `$recallEnabled` (config/recall_pilot.php + this course's switch) turns the
    tap-token save half and the one-week check link on.
--}}
@extends('layouts.student')

@section('title', $pack['title'])
@section('header', 'Чтение — '.$courseTitle)

@section('content')
    <div class="mb-6 flex flex-wrap items-baseline justify-between gap-3">
        <a href="{{ route('student.reading.course.index', $course) }}" class="text-sm text-gray-400 hover:text-brand transition-colors">← Все тексты курса</a>
        @if($recallEnabled ?? false)
            <a href="{{ route('student.recall.index', $course) }}" class="text-sm text-[#2AABEE] hover:underline">Проверка через неделю →</a>
        @endif
    </div>

    @if($recallEnabled ?? false)
        <p class="max-w-3xl mb-4 text-xs text-gray-500">
            Слова из этого текста попадают в вашу частную колоду «Старт чтения» — ту же, где лежат
            слова из других текстов. Через неделю после сохранения слово вернётся к вам в предложении.
        </p>
    @endif

    @include('reading.partials.pack')
@endsection
