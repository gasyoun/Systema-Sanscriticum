{{-- Низ карточки витрины /online/zhdun: прогресс голосов + сердечко +
     действия. Целиком перерисовывается после голоса (regions.showcase) —
     страница не перезагружается. Сердечко переинициализирует Alpine уже
     клиент (shop.partials.waitlist-vote-script). --}}
@props(['item', 'voted' => false, 'myPref' => null, 'favorited' => false])

@php
    $met = (int) $item->votes_count >= (int) $item->min_payers;
    $heartKey = ($item->course_id && $item->course?->is_visible) ? 'c:'.$item->course_id : 'w:'.$item->slug;
@endphp

<div class="flex items-center justify-between mt-auto pt-4"
     data-waitlist-region="showcase"
     data-waitlist-slug="{{ $item->slug }}">
    <span class="text-xs font-semibold {{ $met ? 'text-emerald-400' : 'text-slate-400' }}"
          data-waitlist-progress="{{ $item->slug }}">
        @if($met)<i class="fas fa-check-circle mr-1"></i>@endif{{ $item->progressLabel('showcase') }}
    </span>

    {{-- H5134 — сердечко «Избранное» рядом с кнопкой голоса: курс есть →
         «c:{id}», без карточки курса → «w:{slug}». Голос ждуна не трогает. --}}
    <div class="flex items-center gap-3">
        @include('shop.partials.favorite-heart', [
            'favoriteKey' => $heartKey,
            'favorited' => $favorited,
        ])

        @include('shop.partials.waitlist-join-actions', [
            'item' => $item,
            'voted' => $voted,
            'myPref' => $myPref,
            'variant' => 'inline',
        ])
    </div>
</div>
