@extends('layouts.student')

@section('title', $pack['title'])
@section('header', 'Чтение с разбором')

@section('content')
    <div class="mb-6">
        <a href="{{ route('student.reading.index') }}" class="text-sm font-bold text-gray-900 underline decoration-brand decoration-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand">← Все тексты курса</a>
    </div>

    @include('reading.partials.pack')
@endsection
