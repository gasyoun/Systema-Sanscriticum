{{-- Блок ждуна на карточке каталога — ЦЕЛИКОМ перерисовывается после голоса
     (MG 14-12-2026: «не нужна перерисовка всей страницы, только кнопки»).
     Поэтому блок живёт отдельным партиалом: его же рендерит
     PublicWaitlistController и отдаёт в JSON как regions.card.
     item — CourseWaitlistItem с votes_count (студенческие голоса),
     voted/myPref — состояние зрителя. --}}
@props(['item', 'voted' => false, 'myPref' => null])

@php
    $met = (int) $item->votes_count >= (int) $item->min_payers;
    $remaining = max(0, (int) $item->min_payers - (int) $item->votes_count);
@endphp

<div class="bg-[#1F2636]/30 rounded-xl py-4 px-4 mt-2 border border-[#1F2636]/50"
     data-testid="course-card-waitlist"
     data-waitlist-region="card"
     data-waitlist-slug="{{ $item->slug }}">
    <div class="flex items-center justify-between gap-2 text-xs mb-2">
        <span class="text-[10px] font-black uppercase tracking-widest text-amber-400">
            <i class="fas fa-bullhorn mr-1"></i>{{ $item->statusLabel() }}
        </span>
        <span class="font-bold {{ $met ? 'text-emerald-400' : 'text-slate-300' }}"
              data-testid="course-card-waitlist-progress"
              data-waitlist-progress="{{ $item->slug }}"
              @if(! $met) title="Голосов до открытия оплаты: {{ $remaining }}" @endif>
            @if($met)<i class="fas fa-check-circle mr-1"></i>@endif{{ $item->progressLabel('card') }}
        </span>
    </div>
    @if($item->earliest_start_at)
        <p class="text-[11px] text-slate-500 leading-snug mb-3">
            Старт не раньше {{ $item->earliest_start_at->format('d.m.Y') }}.
        </p>
    @endif
    @include('shop.partials.waitlist-join-actions', [
        'item' => $item,
        'voted' => $voted,
        'myPref' => $myPref,
    ])
</div>
