@extends('layouts.student')

@section('title', 'Сегодня')
@section('header', 'Сегодня')

@section('content')
{{-- Метрика кабинета (MG 18-09-2026): cabinet_home_view — каждая загрузка;
     first_cabinet_action — только если ЭТА загрузка первое действие студента
     (сервер считает флаг до эмита, см. StudentController::dashboard). --}}
<span data-metrika-goal="cabinet_home_view" hidden></span>
@if(! empty($metrikaFirstCabinetAction))<span data-metrika-goal="first_cabinet_action" hidden></span>@endif
@php
    /** @var \App\Services\Cabinet\RecoveryState $recovery */
    $recovery = $recovery ?? \App\Services\Cabinet\RecoveryState::normal();
    $suppressOffers = $suppressOffers ?? $recovery->suppressOffers();
    $todayBand = $todayBand ?? ['continue' => null, 'live' => null, 'homework' => null];
@endphp

<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 pb-12 font-nunito">
    <div class="mt-6">
        {{-- Flash от платежных редиректов (анти-дубль, отбивки DebtPaymentController):
             без баннера отказ выглядит как «кнопка ничего не делает». --}}
        @include('student.partials.flash-messages')
    </div>
    <div class="mb-6 mt-6">
        <h2 class="text-3xl md:text-4xl font-extrabold text-[#101010] tracking-tight mb-1">
            Добро пожаловать, {{ auth()->user()->name }}!
        </h2>
        <p class="text-gray-500 text-base">{{ now(auth()->user()->effectiveTimezone() ?? config('app.timezone'))->translatedFormat('l, d F') }}</p>
        <div class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1">
            {{-- H4463: повторный показ welcome-тура (тот же гейт, что у партиала) --}}
            @if (config('features.cabinet_tour') && ! \App\Support\Impersonation::isActive())
            <button type="button" x-on:click="$dispatch('open-cabinet-tour')"
                    class="inline-flex items-center gap-1.5 text-sm font-bold text-brand hover:underline">
                <i class="fas fa-route text-xs"></i> Обзор кабинета
            </button>
            @endif
            {{-- Студент сам пишет отзыв (/dvaram/otzyv). На легаси-дашборде кнопка была,
                 а гибридный «Сегодня» (прод, CABINET_HYBRID) её не показывал — страницу
                 находили только по прямой ссылке. --}}
            @if (config('features.student_testimonials'))
            <a href="{{ route('student.testimonial.create') }}"
               class="inline-flex items-center gap-1.5 text-sm font-bold text-brand hover:underline"
               data-analytics="hybrid-home-testimonial">
                <i class="fas fa-comment-dots text-xs"></i> Оставить отзыв
            </a>
            @endif
            {{-- Смена пароля: на легаси-дашборде кнопка была, на hybrid (прод) пропала
                 вместе с модалкой — студенту после входа по ссылке негде задать пароль. --}}
            <button type="button" x-on:click="$dispatch('open-change-password')"
                    class="inline-flex items-center gap-1.5 text-sm font-bold text-brand hover:underline"
                    data-analytics="hybrid-home-change-password">
                <i class="fas fa-key text-xs"></i> Сменить пароль
            </button>
        </div>
    </div>

    {{-- Подписка кабинета: какой уровень куплен и до когда. Это статус, а не
         оффер — в recovery-состоянии остаётся (партиал сам гасит кнопку
         продления). Рисует себя только владельцу платного периода. --}}
    @include('student.partials.membership-status')

    {{-- Гостевые места «Бесплатное знакомство» — привилегия платившего студента.
         Поднято выше списка «Мои курсы», чтобы было заметно; в recovery-состоянии
         (проблема с оплатой) оффер подавляется, как и прочие. --}}
    @unless ($suppressOffers)
        @include('student.partials.guest-seats')
    @endunless

    @include('student.partials.guest-recordings')

    @include('student.partials.hindi-programme-playlist-card', ['hindiPlaylist' => $hindiPlaylist ?? null])

    {{-- R29.2 recovery banner leads; offers suppressed --}}
    @if ($recovery->active)
        <section class="mb-6 rounded-2xl border border-red-200 bg-red-50 p-5 md:p-6" aria-label="Проблема с доступом" data-cabinet-mode="recovery">
            <h3 class="text-lg font-extrabold text-red-900 mb-2">{{ $recovery->headline }}</h3>
            <p class="text-sm text-red-800/90 mb-4 leading-relaxed">{{ $recovery->detail }}</p>
            <div class="flex flex-wrap gap-3 items-center">
                @if ($recovery->ctaUrl)
                    <a href="{{ $recovery->ctaUrl }}"
                       class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-red-700 hover:bg-red-800 text-white text-sm font-bold shadow-sm">
                        {{ $recovery->ctaLabel ?? 'Исправить' }}
                    </a>
                @endif
                <a href="{{ route('student.messages') }}"
                   class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-red-200 bg-white text-red-800 text-sm font-bold hover:border-red-400">
                    Написать куратору
                </a>
            </div>
            <p class="mt-4 text-xs text-red-700/80">
                Уже оплаченные и живые занятия, к которым у вас есть доступ, продолжают работать.
                Предложений о покупках в этом состоянии нет.
            </p>
        </section>
    @endif

    {{-- R29.1 «Сегодня» composite band --}}
    <section class="mb-8 grid grid-cols-1 md:grid-cols-2 gap-4" aria-label="Сегодня" data-today-band>
        @if (! empty($todayBand['continue']))
            @php $c = $todayBand['continue']; @endphp
            <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm" data-today-continue>
                <p class="text-[10px] font-bold uppercase tracking-widest text-gray-400 mb-2">Продолжить</p>
                <h3 class="text-lg font-extrabold text-[#101010] mb-1">{{ $c['title'] ?? 'Обучение' }}</h3>
                <p class="text-sm text-gray-600 mb-1">{{ $c['body'] ?? '' }}</p>
                @if (! empty($c['meta']))
                    <p class="text-xs text-gray-400 mb-3">{{ $c['meta'] }}</p>
                @endif
                @if (! empty($c['cta']['url']))
                    {{-- CTA обязан уважать method: платежные действия (bundle-долг,
                         взнос рассрочки) — POST-роуты, голая ссылка дает 405. --}}
                    @if (($c['cta']['method'] ?? 'GET') === 'POST')
                        <form method="POST" action="{{ $c['cta']['url'] }}">
                            @csrf
                            <button type="submit"
                                    class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold"
                                    data-track-event="cabinet.continue.click"
                                    data-track-kind="{{ $c['kind'] ?? 'lesson' }}" data-track-surface="today-band">
                                {{ $c['cta']['label'] ?? 'Открыть' }}
                            </button>
                        </form>
                    @else
                        {{-- TAB («Открыть долги», #debts) — в hybrid-шелле вкладок нет,
                             ведем на страницу «Оплата и доступ». --}}
                        <a href="{{ ($c['cta']['method'] ?? 'GET') === 'TAB' ? route('student.access') : $c['cta']['url'] }}"
                           class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-brand hover:bg-brand-hover text-white text-sm font-bold"
                           data-track-event="cabinet.continue.click"
                           data-track-kind="{{ $c['kind'] ?? 'lesson' }}" data-track-surface="today-band">
                            {{ $c['cta']['label'] ?? 'Открыть' }}
                        </a>
                    @endif
                    @if (! empty($c['per_block_url']))
                        {{-- features.debt_pay_per_block: поблочные кнопки живут на «Оплата и доступ» --}}
                        <a href="{{ $c['per_block_url'] }}"
                           class="mt-2 block text-sm font-semibold text-brand underline-offset-2 hover:underline"
                           data-track-event="cabinet.continue.click"
                           data-track-kind="debt-per-block" data-track-surface="today-band">
                            Оплатить по одному блоку
                        </a>
                    @endif
                @endif
            </div>
        @endif

        @if (! empty($todayBand['live']))
            @php $live = $todayBand['live']; @endphp
            <div class="rounded-2xl border border-emerald-100 bg-emerald-50/60 p-5 shadow-sm" data-today-live>
                <p class="text-[10px] font-bold uppercase tracking-widest text-emerald-700 mb-2">Живое занятие</p>
                <h3 class="text-lg font-extrabold text-[#101010] mb-1">{{ $live['title'] }}</h3>
                <p class="text-sm text-gray-600 mb-3">{{ $live['meta'] }}</p>
                <a href="{{ $live['url'] }}"
                   class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-emerald-200 bg-white text-emerald-800 text-sm font-bold hover:border-emerald-400">
                    К расписанию
                </a>
            </div>
        @endif

        {{-- R29.1 third element: only when homework was returned --}}
        @if (! empty($todayBand['homework']))
            @php $hw = $todayBand['homework']; @endphp
            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm md:col-span-2" data-today-homework-rework>
                <p class="text-[10px] font-bold uppercase tracking-widest text-amber-700 mb-2">Домашнее</p>
                <h3 class="text-lg font-extrabold text-[#101010] mb-1">{{ $hw['title'] }}</h3>
                <p class="text-sm text-gray-600 mb-1">{{ $hw['body'] }}</p>
                @if (! empty($hw['meta']))
                    <p class="text-xs text-gray-400 mb-3">{{ $hw['meta'] }}</p>
                @endif
                <a href="{{ $hw['cta']['url'] }}"
                   class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-sm font-bold"
                   data-track-event="cabinet.homework.rework.click"
                   data-track-surface="today-band">
                    {{ $hw['cta']['label'] }}
                </a>
            </div>
        @endif
    </section>

    @if (! $recovery->active)
        @include('student.partials.onboarding-checklist')
    @endif

    <div class="mb-3 text-[10px] font-bold uppercase tracking-widest text-gray-400">Мои курсы</div>

    <div class="space-y-3 mb-10">
        @forelse ($courses as $course)
            @php
                $next = $nextLessonByCourseId[$course->id] ?? null;
                $debt = $debtsByCourseId[$course->id] ?? null;
                // Долг показываем своей веткой (вкладка долгов), кнопку продления — без долга.
                $paidUntil = $debt === null ? ($paidUntilByCourseId[$course->id] ?? null) : null;
                $nbPay = $paidUntil->next_block_pay ?? null;
            @endphp
            <article class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm flex flex-col sm:flex-row sm:items-center gap-4 justify-between">
                <div class="min-w-0">
                    <h3 class="text-base font-extrabold text-[#101010] truncate">
                        <a href="{{ route('student.course', $course->slug) }}" class="hover:text-brand">{{ $course->title }}</a>
                    </h3>
                    <p class="text-xs text-gray-500 mt-1">
                        @if ($debt)
                            <span class="text-red-600 font-bold">требует внимания по оплате</span>
                        @elseif ($next)
                            следующий: {{ $next->title }}
                        @else
                            все доступные уроки пройдены
                        @endif
                    </p>
                    {{-- Оплатить следующий блок (MG 12-10-2026): тариф block_N + цена
                         как в чекауте; null — тарифа нет, оплата через куратора. --}}
                    @if ($nbPay !== null)
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <span class="text-xs font-semibold text-emerald-700">
                                Оплачено до блока №{{ $paidUntil->block->number }}@if($paidUntil->block->ends_at) (до {{ $paidUntil->block->ends_at->format('d.m.Y') }})@endif
                            </span>
                            <a href="{{ $nbPay['url'] }}"
                               data-track-event="access.renewal.start" data-track-kind="block" data-track-surface="hybrid-home"
                               class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-brand hover:bg-brand-hover text-white text-xs font-bold rounded-lg transition-colors">
                                <i class="fas fa-credit-card text-[10px]"></i>
                                <span>Оплатить блок №{{ $nbPay['number'] }}@if($nbPay['amount'] > 0) — {{ number_format($nbPay['amount'], 0, ',', ' ') }} ₽@endif</span>
                            </a>
                        </div>
                    @endif
                </div>
                <a href="{{ route('student.course', $course->slug) }}"
                   aria-label="Открыть курс: {{ $course->title }}"
                   class="shrink-0 inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-gray-200 text-sm font-bold text-gray-700 hover:border-brand hover:text-brand">
                    Открыть курс
                </a>
            </article>
        @empty
            <p class="text-sm text-gray-500">Пока нет активных курсов. Если вы только оплатили — доступ откроется в течение нескольких минут.</p>
        @endforelse
    </div>

    @unless ($suppressOffers)
        @include('student.partials.favorites-card')
    @endunless

    {{-- Offer slot: R29 precedence — recovery → zero offers --}}
    @unless ($suppressOffers)
        {{-- Phase 1: no ladder/ownership offers yet (Phase 2–3). Slot reserved. --}}
    @endunless

    <div class="text-[10px] font-bold uppercase tracking-widest text-gray-400 mb-2">Инструменты</div>
    <nav class="flex flex-wrap gap-4 text-sm font-bold text-gray-500" aria-label="Учебные инструменты">
        @if (config('srs.enabled'))
            <a href="{{ route('student.srs') }}" class="hover:text-brand">Карточки</a>
        @endif
        <a href="{{ route('student.dashboard') }}#prana" class="hover:text-brand">Прана</a>
        <a href="{{ route('student.progress') }}" class="hover:text-brand">Сертификаты</a>
        <a href="{{ route('student.open-lessons') }}" class="hover:text-brand">Записи открытых уроков</a>
        @if (config('features.student_testimonials'))
            <a href="{{ route('student.testimonial.create') }}" class="hover:text-brand">Оставить отзыв</a>
        @endif
    </nav>
</div>

{{-- H4463: welcome-тур (автопоказ 1 раз + кнопка «Обзор кабинета» выше) --}}
@include('student.partials.cabinet-tour')

@include('student.partials.change-password-modal')

@endsection
