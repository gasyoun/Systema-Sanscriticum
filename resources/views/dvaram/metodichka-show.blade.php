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
</div>
@endsection
