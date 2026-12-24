@extends('layouts.student')

@section('title', $item['title'])
@section('header', $item['title'])

@section('content')
@php
    $query = request()->query('q');
    $returnSearch = is_string($query) ? trim($query) : '';
    $returnPage = filter_var(request()->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
@endphp
<div class="max-w-3xl mx-auto px-4 sm:px-6 pb-12 overflow-x-hidden">
    <p class="text-sm text-gray-500 mb-4">
        {{-- H2869: оранжевый текст на кремовом фоне — 3.3:1 < AA; темный текст
             с фирменным подчеркиванием сохраняет акцент и проходит аудит. --}}
        <a href="{{ route('student.visualdcs.index', ['surface' => $surface, 'q' => $returnSearch !== '' ? $returnSearch : null, 'page' => $returnPage !== false ? $returnPage : null]) }}" class="font-bold text-gray-900 underline decoration-brand decoration-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand">← к списку</a>
    </p>

    @if (session('success'))
        <p class="mb-4 text-sm text-green-700 bg-green-50 border border-green-200 rounded-xl px-4 py-2" role="status">{{ session('success') }}</p>
    @endif

    <article class="bg-white border border-gray-200 rounded-2xl p-5 space-y-4">
        {{-- H2869: gray-400 на белой карточке — 2.5:1, далеко до AA 4.5:1. --}}
        <p class="text-xs uppercase tracking-widest text-gray-500">{{ $surface }} · {{ $item['tier'] }}</p>
        <h1 class="text-2xl font-extrabold text-gray-900 break-words">{{ $item['title'] }}</h1>

        @if($surface === 'passage')
            <p class="text-sm text-gray-500">{{ $item['src'] }} · {{ $item['genre'] }}</p>
            <p class="text-lg leading-relaxed text-gray-900 whitespace-pre-wrap break-words font-serif">{{ $item['txt'] }}</p>
            @if(!empty($item['links']))
                <h2 class="text-sm font-bold text-gray-700">Связанные формы</h2>
                <ul class="text-sm text-gray-700 space-y-1">
                    @foreach($item['links'] as $link)
                        <li class="break-words">{{ $link['form'] }} — {{ $link['exampleText'] }}</li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-gray-500">У этого пассажа нет сверки с конкордансом — это известный пробел контракта, не ошибка.</p>
            @endif
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <caption class="sr-only">Ячейки парадигмы</caption>
                    <thead>
                        <tr class="text-left text-gray-500">
                            <th scope="col" class="py-2 pr-3">Ячейка</th>
                            <th scope="col" class="py-2">Формы</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(($item['cells'] ?? []) as $cell)
                            <tr class="border-t border-gray-100">
                                <th scope="row" class="py-2 pr-3 font-mono text-xs break-all text-left font-normal">{{ $cell['cellId'] ?? ($cell['cell'] ?? '') }}</th>
                                <td class="py-2 break-words">
                                    @forelse(($cell['forms'] ?? []) as $form)
                                        <span class="mr-2">{{ is_array($form) ? ($form[1] ?? '') : $form }}</span>
                                    @empty
                                        <span class="text-gray-500">нет</span>
                                    @endforelse
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </article>

    @if($canWrite)
        <form method="POST" action="{{ route('student.visualdcs.progress', [$surface, rawurlencode($item['id'])]) }}" class="mt-6 bg-white border border-gray-200 rounded-2xl p-5 space-y-3">
            @csrf
            @php
                $statusValue = old('status', $progress?->status ?? 'started');
                $scoreValue = old('score', $progress?->score ?? '');
            @endphp
            <fieldset @error('status') aria-invalid="true" aria-describedby="visualdcs-status-error" @enderror>
                <legend class="text-sm font-bold text-gray-800 mb-2">Отметить прогресс</legend>
                <label class="flex items-center gap-2 text-sm">
                    <input type="radio" name="status" value="started" @checked($statusValue === 'started') class="focus-visible:ring-2 focus-visible:ring-brand">
                    Начал
                </label>
                <label class="flex items-center gap-2 text-sm mt-1">
                    <input type="radio" name="status" value="completed" @checked($statusValue === 'completed') class="focus-visible:ring-2 focus-visible:ring-brand">
                    Пройдено
                </label>
                <label class="flex items-center gap-2 text-sm mt-1">
                    <input type="radio" name="status" value="mastered" @checked($statusValue === 'mastered') class="focus-visible:ring-2 focus-visible:ring-brand">
                    Освоено
                </label>
                @error('status')
                    <p id="visualdcs-status-error" class="mt-2 text-sm text-red-600" role="alert">{{ $message }}</p>
                @enderror
            </fieldset>
            <label class="block text-sm text-gray-700">
                Оценка (0–100)
                <input type="number" name="score" min="0" max="100" value="{{ is_scalar($scoreValue) ? $scoreValue : '' }}"
                       @error('score') aria-invalid="true" aria-describedby="visualdcs-score-error" @enderror
                       class="mt-1 w-full max-w-[8rem] border border-gray-300 rounded-lg px-2 py-1 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand">
            </label>
            @error('score')
                <p id="visualdcs-score-error" class="mt-2 text-sm text-red-600" role="alert">{{ $message }}</p>
            @enderror
            <button type="submit" class="inline-flex items-center px-4 py-2 rounded-xl bg-brand text-white text-sm font-extrabold hover:bg-brand-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-brand">
                Сохранить
            </button>
        </form>
    @endif
</div>
@endsection
