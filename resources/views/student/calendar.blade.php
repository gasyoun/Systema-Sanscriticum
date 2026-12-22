@extends('layouts.student')
@section('title', 'Мое расписание')
@section('header', 'Календарь занятий')

@section('content')
@php
    // H4434 — эффективная зона ученика (null = МСК); dual-display для нон-МСК.
    $tz = $userTz ?? null;
    $isNonMsk = filled($tz) && $tz !== 'Europe/Moscow';
@endphp
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 font-nunito">

    {{-- Заголовок раздела --}}
    <div class="mb-8 md:mb-10">
        <h1 class="text-3xl md:text-4xl font-extrabold text-[#101010] tracking-tight mb-2">
            Расписание занятий
        </h1>
        <p class="text-gray-500 text-lg">
            Ваш личный календарь предстоящих вебинаров и онлайн-встреч.
        </p>
        @if($isNonMsk)
            <p class="text-gray-500 text-sm mt-2">
                <i class="far fa-clock text-brand mr-1"></i>
                Показано ваше время ({{ $tz }}) рядом с московским — занятия идут по МСК.
            </p>
        @endif
        <div class="w-16 h-1.5 bg-brand rounded-full mt-4"></div>
        @if(session('attendance_notice_status'))
            <p class="mt-3 text-sm font-semibold text-green-700 bg-green-50 border border-green-100 rounded-xl px-3 py-2">
                {{ session('attendance_notice_status') }}
            </p>
        @endif
    </div>

    {{-- Подписка на Google Calendar / iCal (Phase 1 фида, без OAuth) --}}
    <div class="mb-8 bg-white rounded-2xl border border-gray-100 p-4 md:p-5 flex flex-col sm:flex-row sm:items-center gap-3">
        <div class="flex-1 min-w-0">
            <p class="font-bold text-[#101010] text-sm md:text-base mb-1">
                <i class="far fa-calendar-plus text-brand mr-1.5"></i>
                Подписаться на расписание в своем календаре
            </p>
            <p class="text-gray-500 text-xs md:text-sm">
                Занятия и даты курса будут появляться автоматически в Google Calendar, Apple Calendar и других приложениях.
            </p>
            <p id="student-calendar-copy-status" role="status" class="text-gray-700 text-xs md:text-sm [&:not(:empty)]:mt-1"></p>
            @if(session('feed_token_status'))
                <p class="text-green-600 text-xs md:text-sm mt-1">{{ session('feed_token_status') }}</p>
            @endif
        </div>
        <div class="flex flex-col sm:flex-row gap-2 shrink-0">
            <a href="{{ $webcalUrl }}"
               class="flex items-center justify-center gap-1.5 px-4 py-2.5 bg-brand hover:bg-[#d6501f] text-white text-xs md:text-sm font-extrabold rounded-xl transition-all uppercase tracking-wide whitespace-nowrap">
                <i class="far fa-calendar-plus"></i>
                Добавить в календарь
            </a>
            <button type="button" id="student-calendar-copy-link"
                    data-feed-url="{{ $feedUrl }}"
                    class="flex items-center justify-center gap-1.5 px-4 py-2.5 bg-gray-50 hover:bg-gray-100 border border-gray-200 text-gray-700 text-xs md:text-sm font-bold rounded-xl transition-all whitespace-nowrap">
                <i class="far fa-copy"></i>
                <span>Скопировать ссылку</span>
            </button>
            <form action="{{ route('student.calendar.feed.regenerate') }}" method="POST"
                  onsubmit="return confirm('Старая ссылка перестанет работать. Продолжить?');">
                @csrf
                <button type="submit"
                        class="flex items-center justify-center gap-1.5 px-4 py-2.5 bg-gray-50 hover:bg-gray-100 border border-gray-200 text-gray-500 hover:text-brand text-xs md:text-sm font-bold rounded-xl transition-all whitespace-nowrap w-full">
                    <i class="fas fa-rotate"></i>
                    Обновить ссылку
                </button>
            </form>
        </div>
    </div>

    <div class="space-y-10">
        @forelse($groupedEvents as $date => $events)

            {{-- БЛОК ОДНОГО ДНЯ --}}
            <div>
                {{-- Разделитель даты --}}
                <div class="flex items-center gap-4 mb-5">
                    <div class="bg-[#101010] text-white px-4 py-1.5 rounded-lg text-sm font-extrabold tracking-widest uppercase shadow-sm flex items-center">
                        <i class="far fa-calendar-alt text-brand mr-2 text-base"></i>
                        {{ $date }}
                    </div>
                    <div class="flex-1 h-px bg-gray-200"></div>
                </div>

                {{-- СЕТКА КАРТОЧЕК --}}
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 md:gap-5">
                    @foreach($events as $event)
                        @php
                            /** @var \App\Models\Schedule $event */
                            $start = $event->start;
                            $end = $event->end?->gt($start)
                                ? $event->end
                                : $start->copy()->addHours(\App\Models\Schedule::DEFAULT_DURATION_HOURS);
                            $isLive = now()->betweenIncluded($start, $end);
                            // Гостевое место (01-12-2026): занятие чужого курса, куда
                            // студент занял место. Такие карточки живут только в
                            // кабинете — напоминаний гостям не отправляем.
                            /** @var \App\Models\ScheduleAccessGrant|null $guestGrant */
                            $guestGrant = $guestSeats[$event->id] ?? null;
                        @endphp

                        {{-- Карточка --}}
                        <div class="bg-white rounded-2xl border {{ $isLive ? 'border-brand/60 shadow-[0_10px_30px_rgba(232,92,36,0.15)]' : 'border-gray-100' }} p-4 md:p-5 hover:shadow-[0_10px_25px_rgba(0,0,0,0.06)] hover:border-brand/30 transition-all duration-300 group flex flex-col h-full relative overflow-hidden">

                            {{-- Оранжевая линия слева (всегда видна, если LIVE) --}}
                            <div class="absolute left-0 top-0 bottom-0 w-1 bg-brand {{ $isLive ? 'opacity-100' : 'opacity-0 group-hover:opacity-100' }} transition-opacity duration-300"></div>

                            {{-- Бейдж LIVE --}}
                            @if($isLive)
                                <div class="absolute top-3 right-3 inline-flex items-center gap-1.5 bg-brand text-white text-[10px] font-extrabold uppercase tracking-widest px-2 py-1 rounded-md shadow-md">
                                    <span class="relative flex h-2 w-2">
                                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-white opacity-75"></span>
                                        <span class="relative inline-flex rounded-full h-2 w-2 bg-white"></span>
                                    </span>
                                    Идет сейчас
                                </div>
                            @endif

                            {{-- Верхний ряд: Время и Тег курса --}}
                            <div class="flex justify-between items-start gap-2 mb-3 {{ $isLive ? 'pr-24' : '' }}">
                                <div class="inline-flex items-center text-xs md:text-sm font-extrabold text-brand bg-orange-50 px-2.5 py-1 rounded-md border border-orange-100/50 shrink-0">
                                    <i class="far fa-clock mr-1.5"></i>
                                    @if($isNonMsk)
                                        {{-- H4434: dual-display «11:00 МСК · 16:00 ваше» (MG 09-09-2026) --}}
                                        {{ \App\Support\Timezone::render($start, $tz) }}
                                        <span class="opacity-50 mx-1">–</span>
                                        {{ \App\Support\Timezone::render($end, $tz) }}
                                    @else
                                        {{ $start->format('H:i') }}
                                        <span class="opacity-50 mx-1">–</span>
                                        {{ $end->format('H:i') }}
                                    @endif
                                </div>

                                @if($event->course)
                                    <div class="text-[9px] md:text-[10px] font-bold uppercase tracking-widest text-gray-400 border border-gray-100 px-2 py-1 rounded bg-gray-50 truncate max-w-[50%]"
                                         title="{{ $event->course->title }}">
                                        {{ $event->course->title }}
                                    </div>
                                @endif
                            </div>

                            {{-- Бейдж гостевого места (чужой курс) --}}
                            @if($guestGrant)
                                <div class="self-start inline-flex items-center gap-1.5 mb-2 px-2 py-1 bg-violet-50 text-violet-600 text-[10px] font-extrabold uppercase tracking-widest rounded border border-violet-100">
                                    <i class="fas fa-door-open"></i>
                                    Гостевое место
                                </div>
                            @endif

                            {{-- Название --}}
                            <h3 class="text-base md:text-lg font-bold text-[#101010] group-hover:text-brand transition-colors leading-tight mb-2 line-clamp-2">
                                {{ filled($event->title) ? $event->title : (filled($event->course?->title) ? $event->course->title : 'Событие') }}
                            </h3>

                            {{-- Описание --}}
                            @if($event->description)
                                <p class="text-gray-500 text-xs md:text-sm line-clamp-2 mb-3">
                                    {{-- Прячем «голую» ссылку, если она дублирует поле link --}}
                                    {{ \Illuminate\Support\Str::of($event->description)->replaceMatches('~https?://\S+~i', '')->trim() }}
                                </p>
                            @endif

                            {{-- Кнопки действий --}}
                            <div class="mt-auto pt-4 border-t border-gray-50 space-y-2">
                                @if($event->link)
                                    {{-- Главная кнопка: На занятие. Идем через трекинг-редирект
                                         (учет посещаемости), он 302-нет на настоящий Zoom-URL. --}}
                                    <a href="{{ route('class.join', $event) }}"
                                       target="_blank"
                                       rel="noopener noreferrer"
                                       data-track-event="zoom.join.click"
                                       aria-label="Подключиться к занятию через Zoom"
                                       class="flex items-center justify-center gap-2 w-full px-4 py-3 bg-brand hover:bg-[#d6501f] text-white text-sm md:text-base font-extrabold rounded-xl transition-all shadow-[0_4px_12px_rgba(232,92,36,0.25)] hover:shadow-[0_8px_20px_rgba(232,92,36,0.4)] hover:-translate-y-0.5 active:translate-y-0 uppercase tracking-wide">
                                        <i class="fas fa-video text-base"></i>
                                        На занятие
                                        @if($isLive)
                                            <span class="relative flex h-2 w-2 ml-1">
                                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-white opacity-75"></span>
                                                <span class="relative inline-flex rounded-full h-2 w-2 bg-white"></span>
                                            </span>
                                        @endif
                                    </a>
                                @endif

                                {{-- Гостевое место: отменить своё (право вернётся) --}}
                                @if($guestGrant && $guestGrant->isSelfService())
                                    <form method="POST" action="{{ route('student.guest-seat.destroy', $event) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit"
                                                class="w-full px-4 py-2.5 bg-white border border-violet-200 text-violet-700 hover:bg-violet-50 text-sm font-bold rounded-xl transition-all">
                                            Освободить место
                                        </button>
                                    </form>
                                @elseif($guestGrant)
                                    <p class="text-[11px] text-gray-400 text-center">
                                        Место выдал куратор — отмена через него.
                                    </p>
                                @endif

                                {{-- H2317: предупредить куратора заранее (гостю не предлагаем:
                                     он не в группе занятия, куратору это не адресовано) --}}
                                @if(!empty($attendanceNoticesEnabled) && !$guestGrant)
                                    @php
                                        /** @var \App\Models\ScheduleAttendanceNotice|null $myNotice */
                                        $myNotice = $myNotices[$event->id] ?? null;
                                    @endphp
                                    <div class="rounded-xl border border-gray-100 bg-gray-50/80 p-2.5 space-y-2">
                                        <p class="text-[11px] font-bold uppercase tracking-wide text-gray-500 px-0.5">
                                            Если не сможете быть как обычно
                                        </p>
                                        @if($myNotice)
                                            <div class="flex items-center justify-between gap-2 px-1">
                                                <span class="text-xs font-semibold text-[#101010]">
                                                    {{ $myNotice->emoji() }} {{ $myNotice->labelRu() }}
                                                </span>
                                                <form method="POST" action="{{ route('student.calendar.notice.destroy', $event) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit"
                                                            class="text-[11px] font-bold text-gray-500 hover:text-brand underline-offset-2 hover:underline">
                                                        Снять
                                                    </button>
                                                </form>
                                            </div>
                                        @endif
                                        <div class="grid grid-cols-2 gap-1.5">
                                            @foreach($noticeOptions as $opt)
                                                <form method="POST" action="{{ route('student.calendar.notice.store', $event) }}">
                                                    @csrf
                                                    <input type="hidden" name="status" value="{{ $opt['status'] }}">
                                                    <button type="submit"
                                                            class="w-full px-2 py-2 text-[11px] md:text-xs font-bold rounded-lg border transition-all
                                                            {{ $myNotice && $myNotice->status === $opt['status']
                                                                ? 'bg-brand border-brand text-white'
                                                                : 'bg-white border-gray-200 text-gray-700 hover:border-brand/50 hover:text-brand' }}">
                                                        {{ $opt['emoji'] }} {{ $opt['short'] }}
                                                    </button>
                                                </form>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                @if($event->course)
                                    {{-- Кнопка к материалам курса --}}
                                    <a href="{{ route('student.course', $event->course->slug) }}"
                                       class="flex items-center justify-center gap-1.5 w-full px-4 py-2.5 bg-gray-50 hover:bg-gray-100 border border-gray-200 text-gray-700 hover:text-brand text-sm font-bold rounded-xl transition-all">
                                        <i class="fas fa-book-open text-xs opacity-70"></i>
                                        Материалы курса
                                        <i class="fas fa-arrow-right ml-1 text-xs opacity-70"></i>
                                    </a>
                                @endif

                                {{-- Если ничего нет — мягкий placeholder --}}
                                @if(!$event->link && !$event->course)
                                    <div class="text-center text-xs text-gray-400 italic py-2">
                                        Подробности уточняйте у куратора
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

        @empty
            {{-- ПУСТОЕ СОСТОЯНИЕ --}}
            <div class="text-center py-16 bg-white rounded-[2rem] border border-dashed border-gray-200 shadow-sm mt-8 max-w-2xl mx-auto">
                <div class="bg-orange-50 rounded-full w-20 h-20 flex items-center justify-center mx-auto mb-5">
                    <i class="far fa-calendar-times text-3xl text-brand"></i>
                </div>
                <h3 class="text-2xl font-extrabold text-[#101010] mb-2">Нет предстоящих занятий</h3>
                <p class="text-gray-500 text-base max-w-sm mx-auto">
                    В ближайшее время в вашем расписании нет запланированных вебинаров или встреч.
                </p>
            </div>
        @endforelse
    </div>
</div>
@endsection

@push('scripts')
<script>
    (() => {
        const button = document.getElementById('student-calendar-copy-link');
        const status = document.getElementById('student-calendar-copy-status');
        let copying = false;

        button.addEventListener('click', async () => {
            if (copying) return;
            copying = true;
            status.textContent = '';

            try {
                await navigator.clipboard.writeText(button.dataset.feedUrl);
                status.textContent = 'Ссылка скопирована.';
            } catch {
                status.textContent = 'Не удалось скопировать ссылку. Можно нажать «Добавить в календарь».';
            } finally {
                copying = false;
            }
        });
    })();
</script>
@endpush
