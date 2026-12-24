@extends('layouts.student')

@section('title', 'Закладки и история')
@section('header', 'Закладки и история')

@section('content')
<div class="max-w-3xl mx-auto px-4 sm:px-6 pb-12">
    <h2 class="text-lg font-bold mb-3">Закладки</h2>
    @if($bookmarks->isEmpty())
        <p class="text-sm text-gray-500 mb-8">Пока пусто.</p>
    @else
        <ul class="space-y-2 mb-8">
            @foreach($bookmarks as $topic)
                <li>
                    @if($topic->isPublished())
                        <a href="{{ route('student.grammar-lab.show', $topic->slug) }}"
                           class="text-[#A94D1F] hover:text-[#8B3E19] underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[#A94D1F]">{{ $topic->title_ru }}</a>
                    @else
                        <span>{{ $topic->title_ru }}</span>
                        <span class="ml-1 text-xs text-gray-500">Снято с публикации</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    <h2 class="text-lg font-bold mb-3">Недавние темы</h2>
    @if($views->isEmpty())
        <p class="text-sm text-gray-500">Истории еще нет.</p>
    @else
        <ol class="space-y-2">
            @foreach($views as $view)
                @php $topic = $topics[$view->topic_id] ?? null; @endphp
                @if($topic)
                    <li class="text-sm">
                        @if($topic->isPublished())
                            <a href="{{ route('student.grammar-lab.show', $topic->slug) }}" class="text-[#A94D1F] hover:text-[#8B3E19] underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[#A94D1F]">{{ $topic->title_ru }}</a>
                        @else
                            <span>{{ $topic->title_ru }}</span>
                            <span class="ml-1 text-xs text-gray-500">Снято с публикации</span>
                        @endif
                        <span class="text-gray-500"> · {{ $view->viewed_at?->timezone(config('app.timezone'))->format('d.m.Y H:i') }}</span>
                    </li>
                @endif
            @endforeach
        </ol>
    @endif
</div>
@endsection
