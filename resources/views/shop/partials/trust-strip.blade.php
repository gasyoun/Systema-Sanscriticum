{{--
    Микродоверие: статичная полоса под hero. Цифры из config/trust.php
    (env-backed, H323): год основания всегда есть; плитка выпускников
    появляется только когда владелец задал честную цифру TRUST_GRADUATES_COUNT.
--}}
@php
    $trustSinceYear = (int) config('trust.since_year');
    $trustGraduates = config('trust.graduates_count');
    $guestBuhlerTerms = auth()->guest()
        && ($course->slug ?? null) === \App\Support\BuhlerLessonPages::COURSE_SLUG
        ? ($longCourseTerms ?? [])
        : [];

    $trust = [
        [
            'icon' => 'fas fa-award',
            'title' => 'С '.$trustSinceYear.' года',
            'text' => 'Преподаем санскрит '.max(1, now()->year - $trustSinceYear).'+ лет — в традиции живых учителей.',
        ],
        ['icon' => 'fas fa-film', 'title' => 'Записи всех занятий', 'text' => 'Доступ к видеозаписям остается с вами навсегда.'],
        ['icon' => 'fas fa-comments', 'title' => 'Полностью на русском', 'text' => 'Объяснения и материалы — на понятном русском языке.'],
    ];

    if ($trustGraduates) {
        array_splice($trust, 1, 0, [[
            'icon' => 'fas fa-user-graduate',
            'title' => number_format($trustGraduates, 0, '.', ' ').'+ учеников',
            'text' => 'Столько человек прошло наши курсы и занятия.',
        ]]);
    }
@endphp
<section class="mb-16 lg:mb-20" data-analytics="trust-strip">
    <div class="grid grid-cols-1 sm:grid-cols-3 {{ count($trust) === 4 ? 'lg:grid-cols-4' : '' }} gap-4">
        @foreach($trust as $item)
            <div class="flex items-start gap-4 rounded-2xl bg-[#111622] border border-[#1F2636] p-5">
                <div class="w-11 h-11 rounded-xl bg-[#1F2636] flex items-center justify-center shrink-0">
                    <i class="{{ $item['icon'] }} text-[#38BDF8]"></i>
                </div>
                <div>
                    @if($item['icon'] === 'fas fa-film' && $guestBuhlerTerms)
                        <div data-testid="guest-buhler-purchase-summary">
                            <div class="text-base font-bold text-white mb-1">Полная цена без подписки</div>
                            <ul class="text-sm text-slate-300 space-y-1">
                                @foreach($guestBuhlerTerms as $term)
                                    <li>{{ $term['months'] }} мес. · {{ $term['blocks_label'] }} · {{ $term['base_price_formatted'] }} ₽</li>
                                @endforeach
                            </ul>
                            <p class="mt-2 text-sm text-slate-400 leading-relaxed">Опубликованные записи оплаченных блоков остаются в личном кабинете бессрочно. Прошлые блоки вне выбранного тарифа продаются отдельно.</p>
                            <a href="#tariffs" class="mt-2 inline-block text-sm font-semibold text-[#38BDF8] hover:text-white">К тарифам и записям</a>
                        </div>
                    @else
                        <div class="text-base font-bold text-white mb-1">{{ $item['title'] }}</div>
                        <p class="text-sm text-slate-400 leading-relaxed">{{ $item['text'] }}</p>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</section>
