@extends('layouts.articles')

@section('title', $bundle['title'] . ' — материалы к курсу санскрита')
@section('meta_description', $bundle['title'] . ': ' . ($bundle['condition'] ?? '') . ' Порядок работы и признак готовности идти дальше.')
@section('og_title', $bundle['title'])
@section('og_description', $bundle['condition'] ?? '')

@php
    $resolve = function (array $ref) use ($materials): array {
        return [$materials[$ref['material']] ?? null, $ref];
    };
@endphp

@push('head')
    <link rel="canonical" href="{{ url('/materialy/' . $bundle['slug']) }}">
@endpush

@section('content')
<main class="container mx-auto px-4 max-w-3xl py-10 md:py-14 font-nunito">

    <nav class="mb-6 text-sm text-gray-500">
        <a href="{{ url('/') }}" class="hover:text-brand transition-colors">Главная</a>
        <span class="mx-2 text-gray-300">/</span>
        <a href="{{ route('materialy.index') }}" class="hover:text-brand transition-colors">Материалы</a>
        <span class="mx-2 text-gray-300">/</span>
        <span class="text-gray-700">{{ $bundle['title'] }}</span>
    </nav>

    <h1 class="text-3xl md:text-4xl font-bold mb-3">{{ $bundle['title'] }}</h1>

    <p class="text-gray-600 mb-2">{{ $bundle['condition'] }}</p>

    @includeWhen(($bundle['slug'] ?? '') === 'makshika', 'materialy.inline.makshika')

    <h2 class="text-xl font-bold mt-8 mb-3 text-brand">Сделать сейчас</h2>
    <ol class="space-y-3 list-decimal list-inside">
        @foreach ($bundle['now'] ?? [] as $ref)
            @php [$m, $r] = $resolve($ref); @endphp
            <li class="rounded-xl border p-4 {{ ($m['status'] ?? '') === 'blocked' ? 'border-gray-200 bg-gray-50' : 'border-orange-200 bg-orange-50/40' }}">
                @if (($m['status'] ?? '') === 'blocked')
                    <div class="font-semibold text-gray-700">{{ $m['title'] ?? $ref['material'] }}</div>
                    <p class="text-sm text-gray-500 mt-1">
                        Ожидает источник: {{ $m['blocker'] ?? 'исходник не восстановлен' }}
                    </p>
                @elseif (($m['status'] ?? '') === 'pending')
                    <div class="font-semibold text-gray-700">{{ $m['title'] ?? $ref['material'] }}</div>
                    <p class="text-sm text-gray-500 mt-1">{{ $m['note'] ?? 'Готовится.' }}</p>
                @else
                    <div class="font-semibold text-gray-900">{{ $m['title'] ?? $ref['material'] }}</div>
                    @if (! empty($m['description']))
                        <p class="text-sm text-gray-600 mt-1">{{ $m['description'] }}</p>
                    @endif
                    @include('materialy._links', ['m' => $m])
                @endif
                @if (! empty($r['note']))
                    <p class="text-sm text-gray-500 mt-1">{{ $r['note'] }}</p>
                @endif
            </li>
        @endforeach
    </ol>

    @if (count($bundle['reference'] ?? []) > 0)
        <h2 class="text-xl font-bold mt-8 mb-3">Для справки</h2>
        <ul class="space-y-3">
            @foreach ($bundle['reference'] as $ref)
                @php [$m, $r] = $resolve($ref); @endphp
                <li class="rounded-xl border border-gray-200 bg-white p-4">
                    <div class="font-semibold text-gray-900">{{ $m['title'] ?? $ref['material'] }}</div>
                    @include('materialy._links', ['m' => $m, 'sections' => $r['sections'] ?? []])
                    @if (! empty($r['note']))
                        <p class="text-sm text-gray-500 mt-1">{{ $r['note'] }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if (count($bundle['optional'] ?? []) > 0)
        <h2 class="text-xl font-bold mt-8 mb-3">По желанию</h2>
        <ul class="space-y-3">
            @foreach ($bundle['optional'] as $ref)
                @php [$m, $r] = $resolve($ref); @endphp
                <li class="rounded-xl border border-dashed border-gray-300 bg-white p-4">
                    @if (($m['status'] ?? '') === 'blocked')
                        <div class="font-semibold text-gray-700">{{ $m['title'] ?? $ref['material'] }}</div>
                        <p class="text-sm text-gray-500 mt-1">
                            Ожидает источник: {{ $m['blocker'] ?? 'исходник не восстановлен' }}
                        </p>
                    @elseif (($m['status'] ?? '') === 'pending')
                        <div class="font-semibold text-gray-700">{{ $m['title'] ?? $ref['material'] }}</div>
                        <p class="text-sm text-gray-500 mt-1">{{ $m['note'] ?? 'Готовится.' }}</p>
                    @else
                        <div class="font-semibold text-gray-900">{{ $m['title'] ?? $ref['material'] }}</div>
                        @include('materialy._links', ['m' => $m])
                    @endif
                    @if (! empty($r['note']))
                        <p class="text-sm text-gray-500 mt-1">{{ $r['note'] }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @else
        <h2 class="text-xl font-bold mt-8 mb-3">По желанию</h2>
        <p class="text-gray-500 text-sm">— в этом наборе необязательных материалов нет.</p>
    @endif

    <section class="mt-10 rounded-xl bg-green-50 border border-green-200 p-5">
        <h2 class="font-bold text-green-800 mb-1">Признак готовности идти дальше</h2>
        <p class="text-gray-700">{{ $bundle['readiness'] }}</p>
    </section>

    @includeWhen(($bundle['slug'] ?? '') === 'slovari', 'materialy.inline.dicts')

    <nav class="mt-10 text-sm">
        <a href="{{ route('materialy.index') }}" class="text-brand hover:underline">← Все наборы материалов</a>
    </nav>

</main>
@endsection
