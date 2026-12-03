@php
    /** @var array $report */
    /** @var \Illuminate\Support\Collection<int,array{prompt:\App\Models\RecallPrompt,sentence:?array,view_sentence:bool}> $unscored */
    /** @var \Illuminate\Support\Collection<int,array{prompt:\App\Models\RecallPrompt,sentence:?array,view_sentence:bool}> $scored */
@endphp
@extends('layouts.student')

@section('title', 'Проверка ответов — '.$courseTitle)
@section('header', 'Проверка ответов — '.$courseTitle)

@section('content')
    @if($status === 'scored')
        <div class="max-w-4xl mb-6 rounded-2xl border border-brand/50 bg-[#1d1410] px-5 py-4 text-sm text-gray-200">
            Оценка сохранена. Текст ученика не менялся.
        </div>
    @elseif($status === 'not_scorable')
        <div class="max-w-4xl mb-6 rounded-2xl border border-gray-700/60 bg-[#161b28] px-5 py-4 text-sm text-gray-400">
            Оценить можно только ответ, который уже отправлен.
        </div>
    @endif

    {{-- Baseline: the confirmed spec's three measures, numerator and denominator
         always printed beside the percentage; a zero denominator prints «—». --}}
    <section class="max-w-4xl mb-12">
        <h2 class="text-sm font-black uppercase tracking-widest text-gray-500 mb-4">Базовая линия пилота</h2>
        <div class="overflow-x-auto rounded-2xl border border-gray-700/60 bg-[#161b28]">
            <table class="w-full text-sm">
                <thead class="text-left text-xs uppercase tracking-widest text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Показатель</th>
                        <th class="px-4 py-3">Числитель</th>
                        <th class="px-4 py-3">Знаменатель</th>
                        <th class="px-4 py-3">Доля</th>
                    </tr>
                </thead>
                <tbody class="text-gray-300">
                    @foreach($report['measures'] as $measure)
                        <tr class="border-t border-gray-800">
                            <td class="px-4 py-3">{{ $measure['label'] }}</td>
                            <td class="px-4 py-3 font-semibold text-gray-100">{{ $measure['numerator'] }}</td>
                            <td class="px-4 py-3 font-semibold text-gray-100">{{ $measure['denominator'] }}</td>
                            <td class="px-4 py-3">
                                @if($measure['percent'] === null)
                                    <span class="text-gray-500" title="Нулевой знаменатель — доля не определена">—</span>
                                @else
                                    {{ number_format($measure['percent'], 1, ',', ' ') }}%
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs text-gray-400">
            <div>читали отрывок <b class="text-gray-200">{{ $report['counts']['readers'] }}</b></div>
            <div>сохранили слово <b class="text-gray-200">{{ $report['counts']['savers'] }}</b></div>
            <div>были должны проверку <b class="text-gray-200">{{ $report['counts']['due_learners'] }}</b></div>
            <div>вернулись <b class="text-gray-200">{{ $report['counts']['returners'] }}</b></div>
            <div>промптов <b class="text-gray-200">{{ $report['prompts'] }}</b></div>
            <div>первых ответов <b class="text-gray-200">{{ $report['answered'] }}</b></div>
            <div>оценено <b class="text-gray-200">{{ $report['scored'] }}</b></div>
            <div>без ответа к сроку <b class="text-gray-200">{{ $report['unanswered'] }}</b></div>
        </div>
        <p class="mt-3 text-xs text-gray-500">
            Ученик считается один раз при сохранении и при возврате; понимание считается по первому ответу
            на каждый промпт. Промпты без ответа показаны отдельно и в долю не входят.
            Сформировано {{ $report['generated_at'] }}.
        </p>
    </section>

    <section class="max-w-4xl mb-12">
        <h2 class="text-sm font-black uppercase tracking-widest text-gray-500 mb-4">Ждут оценки</h2>

        @forelse($unscored as $entry)
            @php($prompt = $entry['prompt'])
            @php($sentence = $entry['sentence'])
            <article class="mb-5 rounded-2xl border border-gray-700/60 bg-[#161b28] p-5">
                <div class="flex flex-wrap items-baseline justify-between gap-2 text-xs text-gray-500 mb-2">
                    <span>{{ $prompt->user?->name ?? 'ученик #'.$prompt->user_id }} · {{ $prompt->locus }}</span>
                    <span>сохранено {{ $prompt->saved_at?->format('d.m.Y') }} · ответ {{ $prompt->first_answered_at?->format('d.m.Y H:i') }}</span>
                </div>

                @if($entry['view_sentence'])
                    <div class="text-sm italic text-gray-500 mb-2" lang="sa-Latn">{{ $sentence['text'] }}</div>
                    <div class="text-lg leading-relaxed mb-3 text-gray-100">
                        @foreach($sentence['tokens'] as $i => $token)
                            @if($i === $prompt->token_index)
                                <mark class="rounded px-1.5 py-0.5 bg-brand/40 text-white">{{ $token['form'] }}</mark>
                            @else
                                <span class="px-1">{{ $token['form'] }}</span>
                            @endif
                        @endforeach
                    </div>
                @else
                    <p class="text-gray-300 mb-3">Слово: <b lang="sa-Latn">{{ $prompt->target_form }}</b></p>
                @endif

                @if($entry['view_sentence'] && !empty($sentence['tokens'][$prompt->token_index]['gloss_ru']['surface']))
                    <p class="text-xs text-gray-500 mb-3">
                        Ориентир по значению: {{ $sentence['tokens'][$prompt->token_index]['gloss_ru']['surface'] }}
                    </p>
                @endif

                <blockquote class="rounded-xl bg-[#0f1420] border border-gray-800 px-4 py-3 text-sm text-gray-200">
                    {{ $prompt->first_answer }}
                </blockquote>

                <div class="mt-3 flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('student.recall.score', [$course, $prompt->id]) }}">
                        @csrf
                        <input type="hidden" name="verdict" value="{{ \App\Models\RecallPrompt::SCORE_CORRECT }}">
                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-emerald-600/60 text-emerald-300 text-xs hover:bg-emerald-900/20">
                            Зачесть смысл в контексте
                        </button>
                    </form>
                    <form method="POST" action="{{ route('student.recall.score', [$course, $prompt->id]) }}">
                        @csrf
                        <input type="hidden" name="verdict" value="{{ \App\Models\RecallPrompt::SCORE_INCORRECT }}">
                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-amber-600/60 text-amber-300 text-xs hover:bg-amber-900/20">
                            Не зачтено
                        </button>
                    </form>
                </div>
            </article>
        @empty
            <p class="text-sm text-gray-500">Новых ответов нет.</p>
        @endforelse
    </section>

    @if($scored->isNotEmpty())
        <section class="max-w-4xl">
            <h2 class="text-sm font-black uppercase tracking-widest text-gray-500 mb-4">Уже оценено</h2>
            <ul class="space-y-2">
                @foreach($scored as $entry)
                    @php($prompt = $entry['prompt'])
                    <li class="flex flex-wrap items-baseline justify-between gap-3 rounded-xl bg-[#12151f] border border-gray-800 px-4 py-3 text-sm">
                        <span class="text-gray-300">
                            {{ $prompt->user?->name ?? 'ученик #'.$prompt->user_id }} ·
                            <b lang="sa-Latn">{{ $prompt->target_form }}</b>
                            <span class="text-gray-600 text-xs ml-1">{{ $prompt->locus }}</span>
                        </span>
                        @if($prompt->score === \App\Models\RecallPrompt::SCORE_CORRECT)
                            <span class="text-xs text-emerald-400">зачтено</span>
                        @else
                            <span class="text-xs text-amber-400">не зачтено</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
