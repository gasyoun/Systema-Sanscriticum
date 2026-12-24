@extends('layouts.promo')

@section('content')
    {{-- BreadcrumbList (schema.org) — Главная → текущий лендинг. JSON-LD в body валиден. --}}
    @include('partials.schema-breadcrumbs', ['crumbs' => [
        ['name' => 'Главная', 'url' => url('/')],
        ['name' => $page?->title],
    ]])

    <main class="builder-sections">
        @foreach($page->content as $block)
            @continue(! is_array($block) || ! is_string($block['type'] ?? null) || ! is_array($block['data'] ?? null))
            @includeIf("promo.blocks.{$block['type']}", ['data' => $block['data']])
        @endforeach
    </main>
@endsection
