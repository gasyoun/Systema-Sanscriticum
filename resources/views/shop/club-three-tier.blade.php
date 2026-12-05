{{--
    H8790 — витрина трёх планов кабинета (03-12-2026): Чандала / Шикша / Арий.

    Источник правды по составу и ценам — handoff H8790 и
    `membership.offer_2026_12`. Страница рендерится ТОЛЬКО при включённом
    `features.membership_three_tier_offer` (default OFF); при выключенном
    флаге MembershipController отдаёт прежнюю 4-карточную `shop.club`.

    Цены на карточке — утверждённая сетка (полный месячный тариф без скидок).
    CTA ведёт на существующий чекаут только для активной строки тарифа;
    строки нет/неактивна — плашка «Появится к запуску», ссылки нет.
    «Всё, что входит в Клуб» в пользовательском тексте относится к
    предыдущему платному плану, поэтому здесь он назван «Шикша».
--}}
@extends('layouts.shop')

@section('title', 'Тарифы личного кабинета')

@php
    $metaDescription = 'Три плана личного кабинета Общества ревнителей санскрита: Чандала — бесплатно, Шикша — тренажёры, конкорданс грамматик и методички, Арий — записи, библиотека курсов и «Пахтание океана».';
@endphp
@section('meta_description', $metaDescription)

@section('content')
<div class="min-h-screen bg-[#0A0D14] text-white py-16 lg:py-24 relative overflow-hidden font-sans">
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-12 relative z-10">

        <div class="text-center mb-14">
            <span class="block text-[#38BDF8] text-xs font-bold uppercase tracking-[0.18em] mb-4">Членство школы</span>
            <h1 class="text-4xl md:text-5xl font-extrabold tracking-tight mb-6">Тарифы личного кабинета</h1>
            <p class="text-lg text-slate-400 max-w-3xl mx-auto leading-relaxed">
                Подписка на кабинет с 1 декабря: тренажёры и игры, напоминания о платежах,
                поиск по оцифрованным грамматикам школы. Живые курсы с преподавателем идут
                отдельно — подписка их не заменяет и не повышает цены онлайн-курсов.
            </p>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-14">

            {{-- Чандала — бесплатно --}}
            <div class="bg-[#101521] border border-[#1F2636] rounded-2xl p-7 flex flex-col">
                <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2">Free</p>
                <h2 class="text-xl font-extrabold mb-1">Чандала</h2>
                <div class="flex items-baseline gap-1.5 mb-1">
                    <span class="text-3xl font-extrabold tabular-nums">0</span>
                    <span class="text-slate-400 font-bold text-sm">₽/мес</span>
                </div>
                <p class="text-sm text-slate-500 mb-5">Навсегда и без карты.</p>
                <ul class="space-y-2.5 mb-5">
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>{{ $freeLessonsCount }} открытых вводных урока без ограничений</span>
                    </li>
                    <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                        <i class="fas fa-check text-emerald-400 mt-1"></i>
                        <span>Один доступный урок в месяц из ранее купленного курса</span>
                    </li>
                </ul>
                <p class="text-[11px] font-bold uppercase tracking-widest text-slate-500 mb-2.5">Не входит</p>
                <ul class="space-y-2.5 mb-7">
                    <li class="flex items-start gap-2.5 text-slate-500 text-sm leading-relaxed">
                        <i class="fas fa-xmark text-rose-400/70 mt-1"></i>
                        <span>Непокупные платные курсы, проверка ДЗ и сертификат</span>
                    </li>
                </ul>
                <div class="mt-auto">
                    @auth
                        <a href="{{ route('student.dashboard') }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 text-white text-sm font-bold rounded-xl transition-all">
                            Открыть кабинет
                        </a>
                    @else
                        <a href="{{ route('login') }}"
                           class="flex items-center justify-center w-full px-4 py-3 bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 text-white text-sm font-bold rounded-xl transition-all">
                            Завести бесплатный кабинет
                        </a>
                    @endauth
                </div>
            </div>

            @foreach($cards as $card)
                @php
                    $highlight = $card['tier'] === 'club';
                    $options = collect($card['terms'])->map(fn (array $term) => [
                        'months' => $term['months'],
                        'label' => match ($term['months']) { 3 => '3 мес', 12 => '12 мес', default => '1 мес' },
                        'price' => number_format($term['price'], 0, '.', ' '),
                        'suffix' => match ($term['months']) { 3 => '₽/квартал', 12 => '₽/год', default => '₽/мес' },
                        'url' => ($salesEnabled ?? true) && $term['tariff']
                            ? route('checkout.show', $term['tariff'])
                            : null,
                    ])->values();
                @endphp
                <div class="bg-[#101521] border {{ $highlight ? 'border-[#38BDF8]/50 shadow-[0_0_40px_rgba(56,189,248,0.08)]' : 'border-[#1F2636]' }} rounded-2xl p-7 flex flex-col relative"
                     x-data="{ term: 0, options: {{ Js::from($options) }} }">
                    @if($highlight)
                        <span class="absolute -top-3 left-1/2 -translate-x-1/2 bg-[#38BDF8] text-[#06283C] text-[10px] font-black uppercase tracking-widest rounded-full px-3 py-1 whitespace-nowrap">Выбор большинства</span>
                    @endif
                    <p class="text-[11px] font-black uppercase tracking-widest text-[#38BDF8] mb-2 mt-1">{{ ucfirst($card['tier']) }}</p>
                    <h2 class="text-xl font-extrabold mb-1">{{ $card['label'] }}</h2>
                    <div class="flex items-baseline gap-1.5 mb-1">
                        <span class="text-3xl font-extrabold tabular-nums" x-text="options[term].price">{{ $options->first()['price'] ?? '—' }}</span>
                        <span class="text-slate-400 font-bold text-sm" x-text="options[term].suffix">{{ $options[0]['suffix'] ?? '' }}</span>
                    </div>
                    <p class="text-sm text-slate-500 mb-4">
                        {{ $card['tier'] === 'club' ? 'Инструменты и тексты школы.' : 'Всё из «Шикши» плюс архив.' }}
                    </p>
                    <div class="flex flex-wrap gap-1.5 mb-5">
                        <template x-for="(opt, idx) in options" :key="opt.months">
                            <button type="button" @click="term = idx"
                                    :class="term === idx ? 'bg-[#38BDF8]/20 border-[#38BDF8] text-[#38BDF8]' : 'bg-[#141A28] border-[#1F2636] text-slate-400 hover:text-white'"
                                    class="px-2.5 py-1 rounded-lg border text-xs font-bold transition-colors"
                                    x-text="opt.label"></button>
                        </template>
                    </div>
                    <ul class="space-y-2.5 mb-7">
                        @if($card['tier'] === 'club')
                            <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                                <i class="fas fa-check text-emerald-400 mt-1"></i>
                                <span>Все тренажёры и интерактивные упражнения</span>
                            </li>
                            <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                                <i class="fas fa-check text-emerald-400 mt-1"></i>
                                <span>Поиск по «Конкордансу грамматик» и методички</span>
                            </li>
                            <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                                <i class="fas fa-check text-emerald-400 mt-1"></i>
                                <span>Напоминания, когда и сколько платить</span>
                            </li>
                        @else
                            <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                                <i class="fas fa-check text-emerald-400 mt-1"></i>
                                <span>Всё, что входит в «Шикшу»</span>
                            </li>
                            <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                                <i class="fas fa-check text-emerald-400 mt-1"></i>
                                <span>Архив записей и библиотека курсов</span>
                            </li>
                            <li class="flex items-start gap-2.5 text-slate-300 text-sm leading-relaxed">
                                <i class="fas fa-check text-emerald-400 mt-1"></i>
                                <span>Веб-поиск «Пахтание океана» по параллельным корпусам</span>
                            </li>
                        @endif
                        <li class="flex items-start gap-2.5 text-slate-500 text-sm leading-relaxed">
                            <i class="fas fa-xmark text-rose-400/70 mt-1"></i>
                            <span>Без живых занятий, доп. времени куратора и проверки ДЗ</span>
                        </li>
                    </ul>
                    <div class="mt-auto">
                        <a :href="options[term].url" x-show="options[term].url"
                           href="{{ $options->first()['url'] ?? '#' }}"
                           class="flex items-center justify-center w-full px-4 py-3 {{ $highlight ? 'bg-[#38BDF8] text-[#06283C] hover:bg-[#5CCBF8]' : 'bg-[#141A28] border border-[#1F2636] hover:border-[#38BDF8]/60 text-white' }} text-sm font-bold rounded-xl transition-all">
                            Оплатить
                        </a>
                        <span x-show="!options[term].url" x-cloak
                              class="flex items-center justify-center w-full px-4 py-3 bg-[#0D1119] border border-[#1F2636] text-slate-500 text-sm font-bold rounded-xl">
                            Появится к запуску
                        </span>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="max-w-3xl mx-auto text-slate-400 text-sm leading-relaxed space-y-3">
            <p>
                Подписка оплачивается отдельно от курсов и не отменяет покупки: оплаченные
                курсы остаются с вами, а отмена в кабинете завершает подписку и её права
                в конце оплаченного срока.
            </p>
            <p>
                Подписка поддерживает исследования санскрита в школе и помогает держать
                цены онлайн-курсов ниже. Проверка домашних заданий, живые созвоны и время
                куратора в подписку не входят.
            </p>
        </div>
    </div>
</div>
@endsection
