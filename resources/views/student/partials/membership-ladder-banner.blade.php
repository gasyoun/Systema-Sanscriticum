@php
    /*
     | Баннер запуска лестницы v2 (ADR-0018 п.9).
     |
     | Кому: всем без активного tier — включая владельцев купленных курсов, но
     | текст сразу снимает главный страх («купленные курсы и записи остаются»).
     | Кому не показываем: персоналу (гейт их не режет, баннер был бы ложью) и
     | тем, кто уже закрыл его крестиком (cookie).
     */
    $bannerUser = auth()->user();
    $ladder = app(\App\Services\Membership\LadderV2::class);

    $showLadderBanner = $bannerUser instanceof \App\Models\User
        && $ladder->active()
        && ! in_array($bannerUser->role, \App\Support\Roles::staff(), true)
        && ! app(\App\Services\Membership\ClubEntitlement::class)->isMember($bannerUser)
        && ! request()->cookie('ladder_v2_banner_dismissed');
@endphp

@if($showLadderBanner)
    @php
        // H8790: при включённом трёхтарифном предложении плашка должна говорить
        // «Шикша» и её цену, а не старую «лестницу v2» (Basic = «Оптимальный»).
        $offer = app(\App\Services\Membership\ThreeTierOffer::class);

        if ($offer->enabled()) {
            $bannerTierLabel = $offer->label(\App\Enums\MembershipTier::Club);
            $bannerPrice = number_format(
                (float) ($offer->priceFor(\App\Enums\MembershipTier::Club, 1) ?? \App\Enums\MembershipTier::Club->monthlyPrice()),
                0, '.', ' '
            );
        } else {
            $bannerTierLabel = $ladder->labelFor(\App\Enums\MembershipTier::Basic);
            $bannerPrice = number_format((float) \App\Enums\MembershipTier::Basic->monthlyPrice(), 0, '.', ' ');
        }
    @endphp

    <div id="ladder-v2-banner"
         class="mb-4 rounded-2xl border border-[#E8DCC8] bg-white px-4 py-3 sm:px-5 sm:py-4 shadow-sm font-nunito">
        <div class="flex items-start gap-3">
            <div class="flex-1 text-sm sm:text-base text-[#101010] leading-relaxed">
                С 1 декабря библиотека и стандартные упражнения входят в подписку
                «{{ $bannerTierLabel }}» — {{ $bannerPrice }} ₽/мес.
                <span class="text-gray-600">Купленные курсы и записи остаются с вами.</span>
                <a href="{{ route('membership.landing') }}" class="text-brand font-bold hover:underline whitespace-nowrap">
                    Посмотреть тарифы →
                </a>
            </div>
            <button type="button"
                    aria-label="Закрыть сообщение"
                    onclick="document.cookie='ladder_v2_banner_dismissed=1; path=/; max-age=15552000; samesite=lax'; this.closest('#ladder-v2-banner').remove();"
                    class="flex-shrink-0 -mt-1 -mr-1 p-2 text-gray-400 hover:text-gray-700 transition">
                <i class="fas fa-xmark"></i>
            </button>
        </div>
    </div>
@endif
