@php
    /** @var \Illuminate\Support\Collection<int,array{prompt:\App\Models\RecallPrompt,sentence:?array,view_sentence:bool}> $due */
    /** @var \Illuminate\Support\Collection<int,array{prompt:\App\Models\RecallPrompt,sentence:?array,view_sentence:bool}> $upcoming */
    /** @var \Illuminate\Support\Collection<int,array{prompt:\App\Models\RecallPrompt,sentence:?array,view_sentence:bool}> $answered */
@endphp
@extends('layouts.student')

@section('title', 'Проверка через неделю — '.$courseTitle)
@section('header', 'Проверка через неделю')

@section('content')
    <div class="mb-6">
        <a href="{{ route('student.reading.course.index', $course) }}"
           class="text-sm text-gray-400 hover:text-brand transition-colors">← Вернуться к чтению</a>
    </div>

    <p class="text-sm text-gray-400 mb-6 max-w-2xl">
        Через {{ $dueDays }} дн. после сохранения слова вы снова видите предложение, из которого оно взято,
        и объясняете его своими словами. Подойдёт любое объяснение, которое передаёт смысл слова
        <b class="text-gray-200">в этом предложении</b> — контекст можно и нужно использовать.
    </p>

    @if($status === \App\Services\Recall\RecallPilot::STORED)
        <div class="max-w-3xl mb-6 rounded-2xl border border-brand/50 bg-[#1d1410] px-5 py-4 text-sm text-gray-200">
            Ответ сохранён. Первый ответ не переписывается — преподаватель проверит именно его.
        </div>
    @elseif($status === \App\Services\Recall\RecallPilot::ALREADY_ANSWERED)
        <div class="max-w-3xl mb-6 rounded-2xl border border-gray-700/60 bg-[#161b28] px-5 py-4 text-sm text-gray-400">
            Ответ на это слово уже сохранён — повторная отправка не заменяет первый ответ.
        </div>
    @elseif($status === \App\Services\Recall\RecallPilot::NOT_DUE)
        <div class="max-w-3xl mb-6 rounded-2xl border border-gray-700/60 bg-[#161b28] px-5 py-4 text-sm text-gray-400">
            Неделя ещё не прошла: это слово откроется для проверки позже.
        </div>
    @endif

    <section class="max-w-3xl mb-12">
        <h2 class="text-sm font-black uppercase tracking-widest text-gray-500 mb-4">Открыто для проверки</h2>

        @forelse($due as $entry)
            @php($prompt = $entry['prompt'])
            @php($sentence = $entry['sentence'])
            <article class="mb-6 rounded-2xl border border-gray-700/60 bg-[#161b28] p-6">
                <div class="text-xs uppercase tracking-widest text-gray-500 mb-2">{{ $prompt->locus }}</div>

                @if($entry['view_sentence'])
                    @if(!empty($sentence['deva']))
                        <div class="text-lg text-gray-300 leading-relaxed mb-2" lang="sa-Deva">{{ $sentence['deva'] }}</div>
                    @endif
                    <div class="text-sm italic text-gray-500 mb-3" lang="sa-Latn">{{ $sentence['text'] }}</div>
                    <div class="text-xl leading-relaxed mb-4 text-gray-100" data-recall-sentence>
                        @foreach($sentence['tokens'] as $i => $token)
                            @if($i === $prompt->token_index)
                                <mark class="rounded px-1.5 py-0.5 bg-brand/40 text-white" data-recall-target>{{ $token['form'] }}</mark>
                            @else
                                <span class="px-1">{{ $token['form'] }}</span>
                            @endif
                        @endforeach
                    </div>
                @else
                    <p class="text-gray-300 mb-4">Слово: <b lang="sa-Latn">{{ $prompt->target_form }}</b></p>
                @endif

                <p class="text-sm text-gray-400 mb-3">
                    Объясните своими словами, что значит
                    <b class="text-gray-200" lang="sa-Latn">{{ $prompt->target_form }}</b>
                    (лемма <span lang="sa-Latn">{{ $prompt->target_lemma }}</span>) в этом предложении.
                </p>

                <form method="POST" action="{{ route('student.recall.submit', [$course, $prompt->id]) }}">
                    @csrf
                    <textarea name="answer" rows="3" required maxlength="{{ (int) config('recall_pilot.answer_max_chars', 2000) }}"
                              class="w-full rounded-xl border border-gray-700 bg-[#0f1420] text-gray-100 p-3 text-sm focus:border-brand focus:outline-none"
                              placeholder="Например: здесь это слово означает…"></textarea>
                    @error('answer')
                        <p class="text-xs text-red-400 mt-1">{{ $message }}</p>
                    @enderror
                    <button type="submit" class="mt-3 px-4 py-2 rounded-xl bg-brand text-white text-sm font-semibold hover:opacity-90">
                        Отправить первый ответ
                    </button>
                </form>
            </article>
        @empty
            <p class="text-sm text-gray-500">Сейчас проверок нет. Сохраните слово в тексте — проверка откроется через {{ $dueDays }} дн.</p>
        @endforelse
    </section>

    @if($upcoming->isNotEmpty())
        <section class="max-w-3xl mb-12">
            <h2 class="text-sm font-black uppercase tracking-widest text-gray-500 mb-4">Ждут своего срока</h2>
            <ul class="space-y-2">
                @foreach($upcoming as $entry)
                    <li class="flex items-baseline justify-between gap-4 px-4 py-3 rounded-xl bg-[#12151f] border border-gray-800">
                        <span class="text-gray-300 text-sm">
                            <span lang="sa-Latn">{{ $entry['prompt']->target_form }}</span>
                            <span class="text-gray-600 text-xs ml-2">{{ $entry['prompt']->locus }}</span>
                        </span>
                        <span class="text-gray-500 text-xs shrink-0">откроется {{ $entry['prompt']->due_at->format('d.m.Y') }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($answered->isNotEmpty())
        <section class="max-w-3xl">
            <h2 class="text-sm font-black uppercase tracking-widest text-gray-500 mb-4">Первые ответы</h2>
            <ul class="space-y-3">
                @foreach($answered as $entry)
                    @php($prompt = $entry['prompt'])
                    <li class="rounded-xl bg-[#12151f] border border-gray-800 px-4 py-3 text-sm">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <span class="text-gray-300">
                                <b lang="sa-Latn">{{ $prompt->target_form }}</b>
                                <span class="text-gray-600 text-xs ml-2">{{ $prompt->locus }}</span>
                            </span>
                            @if($prompt->score === \App\Models\RecallPrompt::SCORE_CORRECT)
                                <span class="text-xs text-emerald-400">зачтено</span>
                            @elseif($prompt->score === \App\Models\RecallPrompt::SCORE_INCORRECT)
                                <span class="text-xs text-amber-400">не зачтено</span>
                            @else
                                <span class="text-xs text-gray-500">ждёт проверки</span>
                            @endif
                        </div>
                        <p class="mt-2 text-gray-400">{{ $prompt->first_answer }}</p>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
