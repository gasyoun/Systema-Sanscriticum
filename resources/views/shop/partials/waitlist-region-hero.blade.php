{{-- Хиро страницы курса: крупная кнопка «Намерен участвовать» вместо пары
     CTA (H6559). Отдельный партиал, чтобы PublicWaitlistController мог
     перерисовать только её (regions.hero) после голоса. --}}
@props(['item', 'voted' => false, 'myPref' => null, 'application' => false])

<div class="w-full max-w-xs"
     data-testid="course-hero-waitlist"
     data-waitlist-region="hero"
     data-waitlist-slug="{{ $item->slug }}">
    @include('shop.partials.waitlist-join-actions', [
        'item' => $item,
        'voted' => $voted,
        'myPref' => $myPref,
        'variant' => 'hero',
        'application' => $application,
    ])
</div>
