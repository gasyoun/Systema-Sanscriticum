@extends('layouts.student')

@section('title', 'Lesson-first разборы Бюлера')
@section('header', 'Lesson-first разборы Бюлера')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 pb-12 space-y-6">
    @if(! $canView)
        <div class="bg-white rounded-xl border border-gray-200 p-6 space-y-4">
            <h2 class="text-lg font-semibold text-gray-900">Поурочные разборы Бюлера — сервис клуба</h2>
            <p class="text-sm text-gray-600">
                Письменные lesson-first материалы: поурочный конкорданс ({{ $totalLessons }} уроков × Кочергина × Кнауэр ×
                Зализняк-1978 × Уитни × SANGRAM) и гиды-маршруты по уроку. Входит в клубную подписку, отдельной покупки нет.
            </p>
            <ul class="text-sm text-gray-700 space-y-1">
                @foreach($teaserLessons as $t)
                    <li class="flex items-start gap-2">
                        <span class="text-gray-400 mt-0.5">🔒</span>
                        <span>Урок {{ $t['lesson'] }} — {{ $t['title'] }}</span>
                    </li>
                @endforeach
                <li class="text-gray-500">… и ещё {{ $totalLessons - count($teaserLessons) }} уроков с полным конкордансом и гидами</li>
            </ul>
            <a href="{{ route('membership.landing') }}" class="inline-block px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">
                Подключить клуб
            </a>
        </div>
    @else
        <div class="bg-white rounded-xl border border-gray-200 p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <p class="text-sm text-gray-600">
                    Поурочный конкорданс Бюлера (48 уроков) + гиды-маршруты ({{ $guidedLessons }} уроков с гидом).
                    Для каждого урока — маршрут чтения по источникам и честные пробелы покрытия.
                </p>
                <p class="text-xs text-gray-500 mt-1">
                    Тренажёры корпуса DCS (глагол, имя, пассаж):
                    <a href="{{ route('student.visualdcs.hub') }}" class="text-indigo-600 hover:underline font-medium">открыть VisualDCS →</a>
                </p>
            </div>
        </div>

        <form method="GET" action="{{ route('student.lesson-first') }}" class="bg-white rounded-xl border border-gray-200 p-4 flex flex-col sm:flex-row sm:items-end gap-3">
            <div class="min-w-0 flex-1">
                <label for="lesson-first-search" class="block mb-1 text-sm font-medium text-gray-700">Поиск по теме, правилу, автору или локусу</label>
                <input
                    id="lesson-first-search"
                    type="text"
                    name="q"
                    value="{{ $q }}"
                    placeholder="Поиск по теме, правилу, автору или локусу..."
                    class="w-full rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                />
            </div>
            <div class="min-w-0 sm:w-56">
                <label for="lesson-first-lesson" class="block mb-1 text-sm font-medium text-gray-700">Урок</label>
                <select id="lesson-first-lesson" name="lesson" class="w-full rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                    <option value="">Все уроки ({{ count($allLessons) }})</option>
                    @foreach($allLessons as $opt)
                        <option value="{{ $opt['lesson'] }}" @selected($selectedLesson === $opt['lesson'])>
                            Урок {{ $opt['lesson'] }} — {{ \Illuminate\Support\Str::limit($opt['title'], 55) }}
                        </option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="shrink-0 px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">
                Найти
            </button>
        </form>

        <div class="text-sm text-gray-600">
            Обратный указатель «тема → уроки»:
            <a href="{{ route('student.lesson-first-topics') }}" class="text-indigo-600 hover:underline font-medium">где ещё тренируется тема →</a>
        </div>

        @forelse($lessons as $lesson)
            <section class="bg-white rounded-xl border border-gray-200 p-5 space-y-4">
                <div class="border-b border-gray-100 pb-3">
                    <h2 class="text-lg font-semibold text-gray-900">Урок {{ $lesson['lesson'] }}. {{ $lesson['title'] }}</h2>
                    @if(! empty($lesson['mdx']))
                        <p class="text-xs text-gray-500 mt-1">{{ $lesson['mdx'] }}</p>
                    @endif
                </div>

                @if(! empty($lesson['guide']))
                    <div class="rounded-lg bg-indigo-50 border border-indigo-200 p-4 space-y-2">
                        <h3 class="font-medium text-indigo-900">Гид-маршрут по уроку</h3>
                        <ol class="text-sm text-gray-800 space-y-1 list-decimal list-inside">
                            @foreach($lesson['guide']['route'] ?? [] as $step)
                                <li>
                                    <span class="font-mono text-indigo-700">{{ $step['locus'] ?? '' }}</span>@if(! empty($step['spot'])) — «{{ $step['spot'] }}»@endif@if(! empty($step['take'])) — {{ $step['take'] }}@endif
                                </li>
                            @endforeach
                        </ol>
                        @if(! empty($lesson['guide']['gaps']))
                            <div class="text-xs text-gray-600 pt-1 border-t border-indigo-100">
                                <span class="font-semibold">Честные пробелы покрытия:</span>
                                <ul class="list-disc list-inside space-y-0.5 mt-1">
                                    @foreach($lesson['guide']['gaps'] as $gap)
                                        <li>{{ $gap }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                @endif

                @foreach($lesson['topics'] as $topic)
                    @php($topicAnchor = \App\Support\LessonFirstTopicAnchor::id((string) $lesson['lesson'], (string) $topic['key']))
                    <div class="rounded-lg bg-stone-50 border border-stone-200 p-4 space-y-2">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 class="font-medium text-gray-900" @once($topicAnchor) id="{{ $topicAnchor }}" tabindex="-1" @endonce>{{ $topic['title'] }}</h3>
                            <span class="text-xs font-mono text-gray-500">{{ $topic['key'] }}</span>
                        </div>
                        @if(! empty($topic['buhler_locus']))
                            <p class="text-xs text-gray-600"><strong>Бюлер:</strong> {{ $topic['buhler_locus'] }}</p>
                        @endif

                        @if(! empty($topic['spots_prepared']))
                            <div class="pt-1">
                                <div class="text-xs font-semibold text-gray-700 mb-1">Параллельные места в грамматиках <span class="font-normal text-gray-400">(сначала русскоязычные — порядок чтения, не силы свидетелей)</span>:</div>
                                <ul class="text-xs text-gray-700 space-y-1 list-disc list-inside">
                                    @foreach($topic['spots_prepared'] as $spot)
                                        <li><span class="font-medium text-indigo-700">{{ $spot['label'] }}</span>: {{ $spot['quote'] }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if(! empty($topic['lemmas']))
                            <div class="pt-2">
                                <div class="text-xs font-semibold text-gray-700 mb-1">Лемма-слой <span class="font-normal text-gray-400">(ряды — только у Зализняка; у Кочергиной класс при глаголе)</span>:</div>
                                <div class="overflow-x-auto">
                                    <table class="text-xs text-gray-700 border border-stone-200 w-full">
                                        <thead>
                                            <tr class="bg-stone-100 text-left">
                                                <th class="px-2 py-1 border-b border-stone-200">Корень</th>
                                                <th class="px-2 py-1 border-b border-stone-200">Глосса</th>
                                                <th class="px-2 py-1 border-b border-stone-200">З-1975</th>
                                                <th class="px-2 py-1 border-b border-stone-200">З-1978</th>
                                                <th class="px-2 py-1 border-b border-stone-200">crosswalk</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($topic['lemmas'] as $lem)
                                                <tr class="align-top">
                                                    <td class="px-2 py-1 font-medium">{{ $lem['root'] ?? '' }}</td>
                                                    <td class="px-2 py-1">{{ $lem['gloss'] ?? '' }}</td>
                                                    <td class="px-2 py-1">{{ $lem['z1975'] ?? '' }}</td>
                                                    <td class="px-2 py-1">{{ $lem['z1978'] ?? '' }}</td>
                                                    <td class="px-2 py-1">{{ $lem['crosswalk'] ?? '' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif

                        @php($siblings = array_values(array_filter($topicSiblings[$topic['key']]['lessons'] ?? [], fn ($s) => ($s['lesson'] ?? '') !== (string) ($lesson['lesson'] ?? ''))))
                        @if(! empty($siblings))
                            <div class="pt-2 border-t border-stone-200 text-xs text-gray-700">
                                <span class="font-semibold">Ещё в уроках:</span>
                                @foreach($siblings as $s)
                                    <a href="{{ route('student.lesson-first', ['lesson' => $s['lesson']]) }}#{{ \App\Support\LessonFirstTopicAnchor::id((string) $s['lesson'], (string) $topic['key']) }}"
                                       class="inline-block bg-white border border-stone-300 rounded px-1.5 py-0.5 mr-1 mb-1 text-indigo-700 hover:bg-indigo-50">
                                        Урок {{ $s['lesson'] }}
                                    </a>
                                @endforeach
                            </div>
                        @endif

                        @if(! empty($topic['exceptions']))
                            <div class="pt-2 border-t border-stone-200 text-xs text-gray-700 space-y-1">
                                @if(! empty($topic['exceptions']['verdict']))
                                    <div><strong>Исключения ({{ $topic['exceptions']['verdict'] }})</strong></div>
                                @endif
                                @foreach(['buhler' => 'Бюлер', 'whitney' => 'Уитни', 'zalizniak-1978' => 'Зализняк-1978', 'kochergina' => 'Кочергина'] as $k => $label)
                                    @if(! empty($topic['exceptions'][$k]))
                                        <div><strong>{{ $label }}:</strong> {{ $topic['exceptions'][$k] }}</div>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </section>
        @empty
            <div class="bg-white rounded-xl border border-gray-200 p-6 text-sm text-gray-600">
                По вашему запросу тем не найдено.
            </div>
        @endforelse
    @endif
</div>
@endsection
