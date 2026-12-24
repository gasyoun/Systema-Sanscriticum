@extends('layouts.student')

@section('title', 'Learn Your Way · '.$lesson->title)
@section('header', 'Learn Your Way')

@section('content')
<div class="max-w-3xl mx-auto px-4 py-6 font-nunito" data-testid="lyw-pack"
     data-lyw-profile="{{ $profileLevel }}/{{ $profileInterest }}">
    <a href="{{ $backUrl }}"
       class="inline-flex items-center gap-2 text-sm text-gray-500 hover:text-brand mb-4">
        <i class="fas fa-arrow-left"></i> К уроку
    </a>

    <div class="bg-white rounded-3xl p-6 md:p-8 shadow-sm border border-gray-100 mb-4">
        @php
            // A base side selects the shared base pack; keep the requested pair in data-lyw-profile.
            $isBasePack = \App\Support\LywProfiles::groupKey($profileLevel, $profileInterest) === 'base';
            $displayLevel = $isBasePack ? 'base' : $profileLevel;
            $displayInterest = $isBasePack ? 'base' : $profileInterest;
            $levelLabels = ['base' => 'база', 'nol' => 'с нуля', 'prodolzhayushchiy' => 'продолжающий'];
            $interestLabels = ['base' => 'база', 'yoga' => 'йога', 'ayurveda' => 'аюрведа', 'kino' => 'кино', 'palomnichestvo' => 'паломничество'];
        @endphp
        <div class="flex flex-wrap items-center gap-2 text-xs font-bold mb-3">
            <span class="px-2.5 py-1 rounded-full bg-indigo-50 text-indigo-700"
                  data-testid="lyw-level">Уровень: {{ $levelLabels[$displayLevel] ?? $displayLevel }}</span>
            <span class="px-2.5 py-1 rounded-full bg-orange-50 text-brand"
                  data-testid="lyw-interest">Интерес: {{ $interestLabels[$displayInterest] ?? $displayInterest }}</span>
            <span class="px-2.5 py-1 rounded-full bg-gray-100 text-gray-600">{{ $manifest['source']['lesson_marker'] ?? '' }}</span>
        </div>
        <div class="prose prose-lg max-w-none text-gray-800 leading-relaxed marker:bg-indigo/10 [&_ol]:list-decimal [&_ol]:pl-6 [&_ul]:list-disc [&_ul]:pl-6">
            {!! \App\Support\LessonPackMarkdown::toHtml($text) !!}
        </div>
    </div>

    <div class="bg-white rounded-3xl p-6 md:p-8 shadow-sm border border-gray-100" data-testid="lyw-mindmap">
        <h2 class="text-lg font-extrabold text-gray-900 mb-3">Mind map занятия</h2>
        <pre data-mermaid-src="{{ asset('vendor/mermaid/mermaid.min.js') }}" class="mermaid overflow-x-auto text-xs bg-gray-50 rounded-2xl p-4">{{ $mindmap }}</pre>
    </div>
</div>

@if(config('lyw.enabled'))
@vite('resources/js/lesson-mindmap.js')
@endif
@endsection
