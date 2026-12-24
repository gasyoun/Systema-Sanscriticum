@extends('layouts.slovar')

@section('title', 'Варианты написания «'.$slug.'» | Словарь санскрита')
@section('canonical', route('slovar.show', $slug))
@section('robots', $indexable ? 'index, follow' : 'noindex, follow')

@section('content')
    <header class="max-w-3xl mx-auto text-center mb-8">
        <h1 class="text-3xl md:text-4xl font-extrabold mb-3">Варианты написания «{{ $slug }}»</h1>
        <p class="text-gray-300">Этому адресу соответствуют разные слова. Выберите нужное написание.</p>
    </header>

    <div class="max-w-3xl mx-auto space-y-4">
        @foreach($spellings as $variant => $entries)
            @php
                $word = $entries->first();
                $target = route('slovar.variant', [$slug, $variant]);
            @endphp
            <section class="bg-[#161b28] border border-gray-700/60 rounded-2xl p-6">
                <h2 class="flex flex-wrap items-baseline gap-3 text-xl font-bold mb-3">
                    @if($word->devanagari)
                        <span class="deva text-white" lang="sa">{{ $word->devanagari }}</span>
                    @endif
                    <a href="{{ $target }}" data-dictionary-variant class="text-brand hover:underline">{{ $word->headword() }}</a>
                </h2>
                <ul class="text-sm text-gray-300 space-y-1">
                    @foreach($entries as $entry)
                        <li id="dictionary-entry-{{ $entry->id }}" class="scroll-mt-24">
                            <a href="{{ $target }}#variant-entry-{{ $entry->id }}" class="hover:text-brand hover:underline">
                                {{ $entry->dictionary?->name ?? 'Словарь' }}
                                <span class="sr-only">({{ $word->headword() }})</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
        <a href="{{ route('slovar.index') }}" class="inline-block text-sm font-bold text-gray-400 hover:text-brand pt-4">
            Ко всем словам
        </a>
    </div>
@endsection
