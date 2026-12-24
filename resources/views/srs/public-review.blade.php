@extends('layouts.shop')

@section('title', $deck?->seoTitle() ?? 'Карточки — пробный режим')
@section('meta_description', $deck?->seoDescription() ?? 'Публичные колоды карточек по санскриту: пробный режим без регистрации, интервальное повторение и разбор ошибок.')

@push('head')
    <link rel="canonical" href="{{ route('srs.deck', ['slug' => $deck?->slug ?? $slug]) }}">

    @include('partials.schema-breadcrumbs', ['crumbs' => array_values(array_filter([
        ['name' => 'Главная', 'url' => url('/')],
        ['name' => 'Колоды', 'url' => url('/koloda')],
        ['name' => $deck?->seoTitle() ?? 'Карточки'],
    ]))])
    @if($deck?->isSeoIndexable() === false || ($deck === null && preg_match('/\Aid-[1-9][0-9]*\z/', $slug) === 1))
        {{-- SEO-META-1: keep generic level shells and generated id fallbacks crawlable, but out of the index. --}}
        <meta name="robots" content="noindex, follow">
    @endif
@endpush

@section('content')
<div class="bg-slate-100 min-h-[70vh]">
    @livewire('srs-review', ['slug' => $slug])
</div>

{{-- H5184 N06 — разбор ошибок: CTA под публичной колодой --}}
<div class="container mx-auto px-4 py-10 max-w-3xl">
    @include('srs.partials.error-analysis-cta')
</div>
@endsection
