{{-- Ссылки одного доступного материала: веб-страница + файлы. Без дублирования:
    один материал = один набор ссылок, наборы переиспользуют. --}}
@php
    $sections = $sections ?? [];
    $zaToc = $zaToc ?? [];
@endphp
@if (! empty($m['web_page']))
    <a href="{{ route($m['web_page']['route']) }}" class="text-brand hover:underline text-sm">
        {{ $m['web_page']['label'] }} →
    </a>
@endif
@if (! empty($m['url']) && ! empty($m['internal']))
    <a href="{{ $m['url'] }}" class="text-brand hover:underline text-sm">{{ $m['title'] }} →</a>
@endif
@if (count($sections) > 0)
    <span class="block text-sm text-gray-600 mt-1">Разделы:
        @foreach ($sections as $anchor)
            <a href="{{ route('materialy.zalizniak') }}#{{ $anchor }}" class="text-brand hover:underline">{{ $zaToc[$anchor] ?? $anchor }}</a>@if (! $loop->last), @endif
        @endforeach
    </span>
@endif
@if (! empty($m['files']))
    <span class="block text-sm text-gray-600 mt-1">Скачать:
        @foreach ($m['files'] as $f)
            @if (! empty($f['missing']))@continue
            @endif
            @if (! empty($f['route']))
                <a href="{{ route($f['route']) }}" class="text-brand hover:underline">{{ $f['label'] }}</a>
            @else
                <a href="{{ asset($f['path']) }}" class="text-brand hover:underline">{{ $f['label'] }}</a>
            @endif
            <span class="text-gray-400">({{ $f['format'] }}, {{ $f['version'] }})</span>@if (! $loop->last), @endif
        @endforeach
    </span>
@endif
@if (! empty($m['version_note']))
    <span class="block text-xs text-gray-400 mt-1">{{ $m['version_note'] }}</span>
@endif
