{{-- Блок «Сбор голосов» на странице курса (/k/{slug}) — целиком
     перерисовывается после голоса (regions.course), чтобы страница не
     перезагружалась. --}}
@props(['item', 'voted' => false, 'myPref' => null, 'application' => false])

@php
    $met = (int) $item->votes_count >= (int) $item->min_payers;
    $isDigitalLiteracy = $item->slug === 'tsifrovaya-gramotnost'
        && $item->course?->slug === 'cifrovaia-gramotnost';
    $fullCoursePriceLabel = $isDigitalLiteracy ? $item->confirmedFullCoursePriceLabel() : null;
    $voteLabel = $fullCoursePriceLabel === null || $application
        ? null
        : (auth()->check() ? 'Хочу в группу, без оплаты' : 'Войти, чтобы проголосовать');
    $hideExpiredLowerBound = $isDigitalLiteracy
        && $item->status === \App\Models\CourseWaitlistItem::STATUS_COLLECTING
        && $item->planned_start_at === null
        && $item->earliest_start_at?->lt(today());
@endphp

<div class="bg-[#111622] rounded-2xl p-8 border border-[#1F2636] text-center max-w-md mx-auto"
     data-testid="course-waitlist-box"
     data-waitlist-region="course"
     data-waitlist-slug="{{ $item->slug }}">
    <div class="w-16 h-16 bg-amber-500/10 rounded-full flex items-center justify-center mx-auto mb-4">
        <i class="fas fa-bullhorn text-2xl text-amber-400"></i>
    </div>
    <h4 class="text-lg font-bold text-white mb-2">{{ $item->statusLabel() }}</h4>
    <p class="text-sm text-slate-400 leading-relaxed mb-4">
        Наберётся минимум голосов — откроется оплата; нужное число оплат к сроку — группа стартует.
    </p>
    <p class="text-sm font-bold mb-1 {{ $met ? 'text-emerald-400' : 'text-white' }}"
       data-testid="course-waitlist-progress"
       data-waitlist-progress="{{ $item->slug }}">
        @if($met)<i class="fas fa-check-circle mr-1"></i>@endif{{ $item->progressLabel('course') }}
    </p>
    @if($fullCoursePriceLabel !== null)
        <p class="text-sm font-bold text-slate-200 mt-3" data-testid="course-waitlist-full-course-price">{{ $fullCoursePriceLabel }}</p>
    @endif
    @if($voteLabel !== null)
        <p class="text-sm text-slate-400 mb-2">
            Голосование без оплаты. @guest Голос будет учтён после входа. @endguest
        </p>
    @endif
    @if($item->earliest_start_at && ! $hideExpiredLowerBound)
        <p class="text-xs text-slate-500 mb-4">Старт не раньше {{ $item->earliest_start_at->format('d.m.Y') }}.</p>
    @else
        <p class="text-xs text-slate-500 mb-4">Дата уточняется.</p>
    @endif
    <div class="max-w-xs mx-auto">
        @include('shop.partials.waitlist-join-actions', [
            'item' => $item,
            'voted' => $voted,
            'myPref' => $myPref,
            'application' => $application,
            'voteLabel' => $voteLabel,
        ])
    </div>
    <a href="{{ route('shop.waitlist') }}#wl-{{ $item->slug }}"
       class="inline-block mt-4 text-xs text-slate-500 hover:text-slate-300 transition-colors">
        Список ожидания: что это и какие курсы ещё собираются
    </a>
</div>
