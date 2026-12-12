{{--
    H2168 — one reading pack of one cohort course.

    Reuses reading.partials.pack unchanged (the SAME reading_pack_v1 contract the
    public demo and the «Старт чтения» cabinet render).

    H8792 opens the «в колоду» half for the course path: $srsAdd is now ON and the
    form posts to the course's own route (student.reading.course.srs.add) instead of
    the cohort one, so the ONE-armed gate stays the course gate. Lookup telemetry
    stays OFF — the pilot needs a saved word and a due card, not a second event stream.
--}}
@extends('layouts.student')

@section('title', $pack['title'])
@section('header', 'Чтение — '.$courseTitle)

@section('content')
    <div class="mb-6">
        <a href="{{ route('student.reading.course.index', $course) }}" class="text-sm text-gray-400 hover:text-brand transition-colors">← Все тексты курса</a>
    </div>

    @include('reading.partials.pack', [
        'srsAdd' => true,
        'lookupTrack' => false,
        'srsAction' => route('student.reading.course.srs.add', [$course, $pack['slug']]),
    ])
@endsection
