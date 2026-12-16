{{--
    Карточка тарифа «весь курс».
    Используется и во вкладке «Весь курс», и в сетке блоков (дубль «за весь курс»),
    чтобы один и тот же тариф выглядел одинаково в обоих местах.
    Ожидает: $tariff, $course, $sellsRecordings, $purchasedKeys.
--}}
@php
    $tariffKey = $tariff->type === 'block' ? 'block_' . $tariff->block_number : 'full';
    $isPurchased = in_array($tariffKey, $purchasedKeys, true);
    $finalPrice = auth()->check() ? $tariff->calculateFinalPriceForUser(auth()->user()) : $tariff->price;
    $discount = auth()->check() ? $tariff->discountInfoForUser(auth()->user()) : ['label' => ''];
@endphp

<div class="bg-gradient-to-b from-[#1A2235] to-[#111622] rounded-2xl p-6 border {{ $isPurchased ? 'border-emerald-500/50' : 'border-brand/30 hover:border-brand hover:-translate-y-1 hover:shadow-[0_12px_40px_-12px_rgba(232,92,36,0.35)]' }} transition-all duration-300 relative overflow-hidden group h-full flex flex-col"
     data-testid="full-tariff-card">

    @if($isPurchased)
        <div class="absolute top-0 right-0 bg-emerald-500 text-white text-[10px] font-black px-4 py-1.5 rounded-bl-xl tracking-wider">
            <i class="fas fa-check-circle mr-1"></i> КУПЛЕНО
        </div>
    @else
        <div class="absolute top-0 right-0 bg-brand text-white text-[10px] font-black px-4 py-1.5 rounded-bl-xl tracking-wider">
            ВЫГОДНО
        </div>
    @endif

    <h4 class="text-xl font-bold text-white mb-2 pr-20">{{ $tariff->title }}</h4>

    <div class="mb-4">
        @if($isPurchased)
            <div class="text-2xl font-black text-emerald-400">Доступ открыт</div>
            <div class="text-sm text-slate-500 mt-1">
                Оплачено: {{ number_format($tariff->price, 0, '.', ' ') }} ₽
            </div>
        @elseif($finalPrice < $tariff->price)
            <div class="flex items-end gap-3 mb-1">
                <div class="text-4xl font-black text-[#38BDF8]">
                    {{ number_format($finalPrice, 0, '.', ' ') }} <span class="text-xl text-[#38BDF8]/70 font-medium">₽</span>
                </div>
                @if($discount['label'] !== '')
                    <span class="bg-emerald-500/20 border border-emerald-500/30 text-emerald-400 text-xs font-black uppercase px-2 py-1 rounded mb-1.5 tracking-wider">
                        Скидка {{ $discount['label'] }}
                    </span>
                @endif
            </div>
            <div class="text-slate-500 line-through text-lg font-medium decoration-slate-600/50">
                {{ number_format($tariff->price, 0, '.', ' ') }} ₽
            </div>
            <div class="text-[11px] text-emerald-400/80 font-bold uppercase tracking-wide mt-1">
                {{ $tariff->priceReductionNoteForUser(auth()->user()) }}
            </div>
        @else
            <div class="text-4xl font-black text-white">
                {{ number_format($tariff->price, 0, '.', ' ') }} <span class="text-xl text-slate-500 font-medium">₽</span>
            </div>
        @endif
    </div>

    @if($tariff->description)
        <p class="text-sm text-slate-400 mb-6 leading-relaxed">{{ $tariff->description }}</p>
    @endif

    <div class="mt-auto">
        @if($isPurchased)
            <a href="{{ route('student.course', $course->slug) }}"
               class="w-full flex justify-center items-center py-4 px-4 bg-emerald-500 text-white text-base font-bold rounded-xl hover:bg-emerald-600 transition-all">
                <i class="fas fa-arrow-right mr-2"></i> Перейти к обучению
            </a>
        @else
            {{-- Бесплатный тариф мини-курса под флагом ведёт на короткую запись (имя + email). --}}
            <a href="{{ config('features.mini_course_quick_enroll') && (float) $tariff->price === 0.0 && $course->slug === config('mini_courses.slug') ? route('mini-course.quick') : route('checkout.show', $tariff->id) }}"
               class="w-full flex justify-center items-center py-4 px-4 bg-brand text-white text-base font-bold rounded-xl hover:bg-brand-hover hover:shadow-[0_0_20px_rgba(232,92,36,0.4)] transition-all">
                {{ $sellsRecordings ? 'Купить запись курса' : 'Записаться на курс' }}
            </a>
        @endif
    </div>
</div>
