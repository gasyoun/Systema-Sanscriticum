@props(['course', 'purchasedByCourse' => [], 'deposit' => null, 'categoryIds' => [], 'nextStep' => [], 'cadence' => null, 'favoriteKeys' => [], 'eager' => false, 'waitlist' => null, 'votedWaitlistIds' => []])

@php
    $courseKeys = $purchasedByCourse[$course->id] ?? [];
    $hasAnyPurchased = !empty($courseKeys);
    $fullPurchased = in_array('full', $courseKeys, true);
    $fullTariff = $course->tariffs->where('type', '!=', 'block')->first();
    $blockTariff = $course->tariffs->where('type', 'block')->sortBy('price')->first();
    $courseDepositAmount = (float) ($course->deposit_amount ?? 0);
    $showDeposit = $deposit?->deposit_enabled && $courseDepositAmount > 0 && ! $hasAnyPurchased;

    // «Идет сейчас» — ручной enum `courses.format`; сам по себе он не говорит НИ
    // когда идет, НИ сколько осталось. Дальше — только выведенное из расписания;
    // нет расписания → строки просто нет (никаких выдуманных дат).
    $cadenceSlot = $cadence?->slotLabel();
    $cadenceNext = $cadence?->nextLabel();
    $cadenceProgress = $cadence?->progressLabel();
    // Плашка фазы: «Начало» / «Конец» — тоже из календаря, не из ручного enum.
    $cadencePhase = $cadence?->phase();
    // H3115: несколько потоков — на карточке общий остаток молчит (он ничей),
    // вместо него короткое «2 потока»; поштучно они названы на странице курса.
    $cadenceStreamCount = $cadence?->hasMultipleStreams() ? $cadence->streams()->count() : 0;
    // Ручные часы приоритетны (владелец мог задать академические), календарные — фолбэк.
    $cardHours = $course->hours_count ?: $cadence?->hours();
    // Плашка курса: дизайнерский баннер 4:3 из course_design_assets, если сдан
    // куратору, иначе обложка витрины (image_path) — прежнее поведение.
    $catalogBadgeUrl = $course->catalogBadgeUrl();
    // Ждун на карточке: CourseWaitlistItem с withCount('votes') или null.
    // Пусто у страниц, которые не прокинули ждун (страница преподавателя), у
    // флага OFF и у курсов вне списка ожидания — тогда низ карточки прежний.
    $waitlistVoted = $waitlist !== null && in_array($waitlist->getKey(), $votedWaitlistIds, true);
    $waitlistMet = $waitlist !== null && (int) $waitlist->votes_count >= $waitlist->min_payers;
    $waitlistRemaining = $waitlist === null ? 0 : max(0, $waitlist->min_payers - (int) $waitlist->votes_count);
@endphp

<div class="relative flex flex-col bg-[#111622] rounded-2xl border border-[#1F2636] hover:border-brand/50 hover:shadow-[0_0_30px_rgba(232,92,36,0.05)] transition-all duration-300 group">

    {{-- ============================================ --}}
    {{-- ОБЛОЖКА                                        --}}
    {{-- ============================================ --}}
    <a href="{{ route('shop.course.show', $course->slug) }}"
       class="relative w-full aspect-[4/3] bg-gradient-to-br from-slate-800 to-[#0A0D14] flex items-center justify-center border-b border-[#1F2636] overflow-hidden group/img block rounded-t-2xl">

        @if($catalogBadgeUrl)
            {{-- H-perf: каталог отдается целиком (~90 карточек). Без lazy это ~28 МБ
                 обложек в первом же запросе. Первый ряд (до 4 карточек в сетке)
                 грузим eager — это LCP; остальное по мере прокрутки.
                 srcset: баннер 4:3 из course_design_assets — исходник 1448×1086,
                 при показе 533×400 это 3,8× лишних пикселей (замер 19-10-2026). --}}
            <x-responsive-image :src="$catalogBadgeUrl"
                 :alt="$course->title"
                 :width="533" :height="400"
                 :loading="$eager ? 'eager' : 'lazy'"
                 :fetchpriority="$eager ? 'high' : null"
                 decoding="async"
                 sizes="(min-width: 1536px) 500px, (min-width: 1024px) 32vw, (min-width: 640px) 45vw, 92vw"
                 class="absolute inset-0 w-full h-full object-cover group-hover/img:scale-105 transition-transform duration-700 opacity-80" />
            <div class="absolute inset-0 bg-gradient-to-t from-[#111622] via-transparent to-transparent opacity-80"></div>
            <div class="absolute inset-0 bg-gradient-to-t from-[#111622] via-transparent to-transparent opacity-80"></div>
        @else
            {{-- Типографская обложка-фолбэк: градиент по цвету категории + имя преподавателя + название --}}
            @php $coverColor = $course->categories->first()?->color ?: '#E85C24'; @endphp
            <div class="absolute inset-0 p-5 flex flex-col group-hover/img:scale-[1.03] transition-transform duration-500"
                 @style(['background-image: linear-gradient(135deg, ' . $coverColor . 'E6 0%, #0A0D14 92%)'])>
                {{-- легкий ॐ-водяной знак --}}
                <i class="fas fa-om absolute -right-4 -bottom-5 text-[7rem] text-white/5 pointer-events-none"></i>
                {{-- преподаватель сверху (отступ справа под бейдж формата, слева — под «Новинку») --}}
                <span @class([
                        'relative pr-24 text-[11px] font-black uppercase tracking-widest text-white/70 line-clamp-1',
                        'pl-24' => $course->isNew(),
                    ])>
                    {{ $course->teacher?->name ?? 'Онлайн-программа' }}
                </span>
                {{-- название крупно, по центру, с отступом снизу под мета-бейджи --}}
                <div class="relative flex-grow flex items-center pb-10">
                    <span class="text-2xl font-extrabold text-white leading-tight line-clamp-3">{{ $course->title }}</span>
                </div>
            </div>
        @endif

        {{-- Бейдж «Новинка» (курс создан недавно) --}}
        @if($course->isNew())
            <div class="absolute top-3 left-3 z-20">
                <span class="inline-flex items-center gap-1.5 bg-emerald-500 text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md shadow-[0_4px_12px_rgba(16,185,129,0.5)] tracking-wider">
                    <i class="fas fa-star text-[10px]"></i>
                    Новинка
                </span>
            </div>
        @endif

        {{-- Бейджи формата (live / enrolling / recorded) и уровня --}}
        <div class="absolute top-3 right-3 z-20 flex flex-col items-end gap-1.5">
            @if($course->isLive())
                <span class="inline-flex items-center gap-1.5 bg-rose-500 text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md shadow-[0_4px_12px_rgba(244,63,94,0.5)] tracking-wider">
                    <span class="w-1.5 h-1.5 rounded-full bg-white animate-pulse"></span>
                    Идет сейчас
                </span>
            @elseif($course->isEnrolling())
                <span class="inline-flex items-center gap-1.5 bg-amber-500 text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md shadow-[0_4px_12px_rgba(245,158,11,0.5)] tracking-wider">
                    <i class="fas fa-bullhorn text-[10px]"></i>
                    {{ $course->recruitmentLabel($cadence) }}
                </span>
            @else
                <span class="inline-flex items-center gap-1.5 bg-indigo-500/90 text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md tracking-wider">
                    <i class="fas fa-play-circle text-[10px]"></i>
                    В записи
                </span>
            @endif

            {{-- Фаза потока из календаря: «Начало» — прошло не больше четырёх
                 занятий, «Конец» — осталось не больше четырёх. Нет расписания
                 или потоков несколько — плашки нет: число было бы выдуманным. --}}
            @if($cadencePhase)
                <span @class([
                    'inline-flex items-center gap-1.5 text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md tracking-wider',
                    'bg-sky-500/90 shadow-[0_4px_12px_rgba(14,165,233,0.45)]' => $cadencePhase === 'starting',
                    'bg-brand shadow-[0_4px_12px_rgba(232,92,36,0.5)]' => $cadencePhase === 'ending',
                ]) data-testid="course-card-phase">
                    <i @class([
                        'fas text-[10px]',
                        'fa-flag' => $cadencePhase === 'starting',
                        'fa-flag-checkered' => $cadencePhase === 'ending',
                    ])></i>
                    {{ $cadencePhase === 'starting' ? 'Начало' : 'Конец' }}
                </span>
            @endif

            @if($course->levelLabel())
                <span class="inline-flex items-center gap-1.5 bg-emerald-500/90 text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md tracking-wider">
                    @if($course->level === 'beginner')<i class="fas fa-seedling text-[10px]"></i>@endif
                    {{ $course->levelLabel() }}
                </span>
            @endif
        </div>

        {{-- Мета-бейджи: лекции, часы --}}
        @if($course->lessons_count || $cardHours)
            <div class="absolute bottom-3 left-3 z-20 flex items-center gap-1.5">
                @if($course->lessons_count)
                    <span class="inline-flex items-center gap-1.5 bg-brand text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md shadow-[0_4px_12px_rgba(232,92,36,0.5)] tracking-wider">
                        <i class="fas fa-play-circle text-[10px]"></i>
                        {{-- НЕ trans_choice: при app.locale='en' он дает «5 лекции» — русские формы через Plural::ru.
                             «Занятие», не «лекция» — большинство курсов ОРС не читает лекции. --}}
                        {{ $course->lessons_count }} {{ \App\Support\Plural::ru($course->lessons_count, 'онлайн-занятие', 'онлайн-занятия', 'онлайн-занятий') }}
                    </span>
                @endif
                @if($cardHours)
                    <span class="inline-flex items-center gap-1.5 bg-black/60 backdrop-blur-sm text-white text-[11px] font-black uppercase px-3 py-1.5 rounded-md tracking-wider border border-white/10">
                        <i class="far fa-clock text-[10px]"></i>
                        {{ $cardHours }} ч
                    </span>
                @endif
            </div>
        @endif
    </a>

    {{-- ============================================ --}}
    {{-- ТЕЛО КАРТОЧКИ                                  --}}
    {{-- ============================================ --}}
    <div class="p-6 sm:p-7 flex flex-col flex-grow justify-between bg-[#111622] z-10 relative rounded-b-2xl">

        <div>
            {{-- Категории --}}
            @if($course->categories->isNotEmpty())
                <div class="flex flex-wrap gap-1.5 mb-3">
                    @foreach($course->categories as $cat)
                        @php $catActive = in_array($cat->id, $categoryIds, true); @endphp
                        {{-- Клик по тегу фильтрует каталог по этой категории (ловит родительский Livewire-компонент) --}}
                        {{-- Активный тег (категория уже в фильтре) — заливка цветом, иначе полупрозрачный фон --}}
                        <a href="{{ route('shop.index.facets', ['facets' => 'kategoriya/'.$cat->slug]) }}"
                                wire:click.stop.prevent="toggleCategory({{ $cat->id }})"
                                title="{{ $catActive ? 'Убрать фильтр по теме' : 'Показать курсы темы' }} «{{ $cat->name }}»"
                                @class([
                                    'text-[11px] font-bold uppercase tracking-widest px-2.5 py-1 rounded cursor-pointer transition-opacity hover:opacity-75',
                                    'ring-1 ring-inset ring-white/20' => $catActive,
                                    'bg-brand text-white' => $catActive && !$cat->color,
                                    'bg-[#1F2636] text-slate-300' => !$catActive && !$cat->color,
                                ])
                                @if($cat->color)
                                    @style([
                                        'background-color: ' . $cat->color . '; color: #fff' => $catActive,
                                        'background-color: ' . $cat->color . '20; color: ' . $cat->color => !$catActive,
                                    ])
                                @endif>
                            {{ $cat->name }}
                        </a>
                    @endforeach
                </div>
            @endif

            <div class="text-[#38BDF8] text-[11px] font-black uppercase tracking-widest mb-2 flex justify-between items-center">
                <span>{{ $course->teacher?->name ?? 'Онлайн-программа' }}</span>
                <span class="flex items-center gap-3">
                    @if($cardHours)
                        <span class="text-slate-500"><i class="far fa-clock mr-1"></i>{{ $cardHours }}ч</span>
                    @endif
                    {{-- H5134 — сердечко «Избранное» на карточке каталога --}}
                    @include('shop.partials.favorite-heart', [
                        'favoriteKey' => 'c:'.$course->id,
                        'favorited' => in_array('c:'.$course->id, $favoriteKeys, true),
                    ])
                </span>
            </div>

            <a href="{{ route('shop.course.show', $course->slug) }}" class="block">
                <h2 class="text-2xl font-bold text-white mb-3 leading-tight group-hover:text-brand transition-colors">
                    {{ $course->title }}
                </h2>
            </a>

            {{-- Ритм живого потока: день/время и сколько занятий осталось. Все —
                 из `schedules`; бейдж «Идет сейчас» сам по себе не отвечал ни
                 «когда», ни «успею ли я еще». Нет календаря — строки нет. --}}
            @if($cadenceSlot || $cadenceNext || $cadenceProgress || $cadenceStreamCount > 1)
                <p class="text-xs text-slate-400 leading-snug mb-3 flex flex-wrap items-center gap-x-2 gap-y-1"
                   data-testid="course-card-cadence">
                    @if($cadenceSlot)
                        <span class="font-bold text-slate-300"><i class="far fa-calendar-alt mr-1 text-[#38BDF8]"></i>{{ $cadenceSlot }}</span>
                    @endif
                    @if($cadenceNext)
                        <span class="text-slate-500">ближайшее — {{ $cadenceNext }}</span>
                    @endif
                    @if($cadenceProgress)
                        <span class="text-amber-400/90 font-bold">{{ $cadenceProgress }}</span>
                    @endif
                    @if($cadenceStreamCount > 1)
                        <span class="text-amber-400/90 font-bold" data-testid="course-card-streams">
                            {{ $cadenceStreamCount }} {{ \App\Support\Plural::ru($cadenceStreamCount, 'поток', 'потока', 'потоков') }}
                        </span>
                    @endif
                </p>
            @endif

            @if($course->description)
                <p class="text-[15px] text-slate-400 line-clamp-3 leading-relaxed mb-4">
                    {{ Str::limit(strip_tags($course->description), 100) }}
                </p>
            @endif

            @if(! empty($nextStep))
                <p id="flagship-next-step-{{ $course->id }}"
                   class="text-[11px] text-slate-500 leading-snug mb-4"
                   data-analytics="next-step"
                   data-flagship="kochergina">
                    <span class="font-bold uppercase tracking-wider text-slate-400">{{ \App\Support\FlagshipExperiments::nextStepEyebrow() }}</span>
                    @foreach($nextStep as $i => $step)
                        @if($i > 0)<span class="text-slate-600" aria-hidden="true"> / </span>@endif
                        <a href="{{ $step['url'] }}"
                           class="text-[#38BDF8] hover:text-white underline-offset-2 hover:underline"
                           data-analytics="next-step-click"
                           data-next-step="{{ $step['key'] }}"
                           onclick="if (typeof window.shopReachGoal === 'function') window.shopReachGoal('next_step_click');">{{ $step['label'] }}</a>
                    @endforeach
                </p>
            @endif
        </div>

        {{-- ============================================ --}}
        {{-- БЛОК ЦЕН И ТАРИФОВ                            --}}
        {{-- ============================================ --}}
        <div class="mt-auto pt-5 border-t border-[#1F2636]/60">

            @if($course->tariffs->count() > 0)

                <div class="space-y-2 mb-5">
                    {{-- Тариф: весь курс --}}
                    @if($fullTariff)
                        @php
                            $fullFinalPrice = auth()->check() ? $fullTariff->calculateFinalPriceForUser(auth()->user()) : $fullTariff->price;
                            $fullDiscount = auth()->check() ? $fullTariff->discountInfoForUser(auth()->user()) : ['label' => ''];
                        @endphp

                        <div class="flex justify-between items-center">
                            <span class="text-slate-400 text-sm font-medium">Весь курс</span>
                            <div class="text-right flex items-center justify-end flex-wrap gap-x-1.5">
                                @if($fullFinalPrice < $fullTariff->price)
                                    <span class="text-slate-500 line-through text-[11px] decoration-slate-600/50">{{ number_format($fullTariff->price, 0, '.', ' ') }}</span>
                                    <span class="font-bold text-[#38BDF8] text-base">{{ number_format($fullFinalPrice, 0, '.', ' ') }} ₽</span>

                                    @if($fullDiscount['label'] !== '')
                                        <span class="text-[10px] text-emerald-400 font-bold uppercase tracking-wide">{{ $fullDiscount['label'] }}</span>
                                    @elseif($fullFinalPrice == 0)
                                        <span class="text-[10px] text-green-400 font-bold uppercase tracking-wide">Куплено</span>
                                    @endif
                                @else
                                    <span class="font-bold text-white text-base">{{ number_format($fullTariff->price, 0, '.', ' ') }} ₽</span>
                                @endif
                            </div>
                        </div>
                    @endif

                    {{-- Тариф: по блокам --}}
                    @if($blockTariff)
                        @php
                            $blockFinalPrice = auth()->check() ? $blockTariff->calculateFinalPriceForUser(auth()->user()) : $blockTariff->price;
                            $blockDiscount = auth()->check() ? $blockTariff->discountInfoForUser(auth()->user()) : ['label' => ''];
                        @endphp

                        <div class="flex justify-between items-center">
                            <span class="text-slate-400 text-sm font-medium">По блокам</span>
                            <div class="text-right flex items-center justify-end flex-wrap gap-x-1.5">
                                @if($blockFinalPrice < $blockTariff->price)
                                    <span class="text-slate-500 line-through text-[11px] decoration-slate-600/50">{{ number_format($blockTariff->price, 0, '.', ' ') }}</span>
                                    <span class="font-bold text-[#38BDF8] text-base">{{ number_format($blockFinalPrice, 0, '.', ' ') }} ₽</span>

                                    @if($blockDiscount['label'] !== '')
                                        <span class="text-[10px] text-emerald-400 font-bold uppercase tracking-wide">{{ $blockDiscount['label'] }}</span>
                                    @endif
                                    <span class="text-[11px] text-slate-500 font-normal">/ блок</span>
                                @else
                                    <span class="font-bold text-[#38BDF8] text-base">
                                        {{ number_format($blockTariff->price, 0, '.', ' ') }} ₽
                                        <span class="text-[11px] text-slate-500 font-normal">/ блок</span>
                                    </span>
                                @endif
                            </div>
                        </div>
                    @endif

                    {{-- H1291: единица «/ блок» объяснена там же, где показана.
                         Только когда показанная цена — за целый блок: у половинного
                         тарифа глосса «4 занятия» удешевляла бы блок вдвое. --}}
                    @if($blockTariff && $blockTariff->block_half === null)
                        <p class="text-[11px] text-slate-500 leading-snug">Блок — обычно 4 занятия.</p>
                    @endif
                </div>

                {{-- Бейдж "куплено" --}}
                @if($hasAnyPurchased)
                    <div class="inline-flex items-center gap-1.5 bg-emerald-500/15 border border-emerald-500/30 text-emerald-400 text-[11px] font-black uppercase tracking-widest px-3 py-1 rounded mb-3">
                        <i class="fas fa-check-circle"></i>
                        {{ $fullPurchased ? 'Весь курс куплен' : 'Блоки куплены' }}
                    </div>
                @endif

                <a href="{{ route('shop.course.show', $course->slug) }}#tariffs"
                   class="flex justify-center items-center w-full py-3.5 px-4 bg-[#1F2636] hover:bg-brand text-white text-sm font-bold rounded-xl transition-all duration-300 group/btn shadow-md hover:shadow-[0_0_15px_rgba(232,92,36,0.4)] hover:-translate-y-0.5">
                    Выбрать тариф
                    <i class="fas fa-arrow-right ml-2 opacity-0 -translate-x-2 group-hover/btn:opacity-100 group-hover/btn:translate-x-0 transition-all duration-300"></i>
                </a>

                @if($showDeposit)
                    <button type="button"
                            onclick="window.dispatchEvent(new CustomEvent('open-deposit-modal', { detail: { action: @js(route('deposit.create', $course->slug)), title: @js($course->title), amount: {{ $courseDepositAmount }} } }))"
                            class="mt-2 flex justify-center items-center w-full py-3 px-4 bg-transparent border border-brand/40 hover:border-brand hover:bg-brand/10 text-brand text-xs font-bold rounded-xl transition-all">
                        <i class="fas fa-bookmark mr-2 text-[10px]"></i>
                        Забронировать за {{ number_format($courseDepositAmount, 0, '.', ' ') }} ₽
                    </button>
                @endif

            @elseif($waitlist)
                {{--  — курс в списке ожидания: вместо мёртвого замка —
                     прогресс голосов и кнопка «Намерен участвовать». Словарь и
                     состояния — как на /online/zhdun; форма — обычный POST
                     (шаред-partial с ожидаемой страницей курса). --}}
                <div class="bg-[#1F2636]/30 rounded-xl py-4 px-4 mt-2 border border-[#1F2636]/50" data-testid="course-card-waitlist">
                    <div class="flex items-center justify-between gap-2 text-xs mb-2">
                        <span class="text-[10px] font-black uppercase tracking-widest text-amber-400">
                            <i class="fas fa-bullhorn mr-1"></i>{{ $waitlist->statusLabel() }}
                        </span>
                        <span class="font-bold {{ $waitlistMet ? 'text-emerald-400' : 'text-slate-300' }}"
                              data-testid="course-card-waitlist-progress"
                              @if(! $waitlistMet) title="Голосов до открытия оплаты: {{ $waitlistRemaining }}" @endif>
                            @if($waitlistMet)
                                <i class="fas fa-check-circle mr-1"></i>Кворум набран
                            @elseif($waitlistRemaining <= 4)
                                Осталось: {{ $waitlistRemaining }}
                            @else
                                {{ $waitlist->votes_count }} из {{ $waitlist->min_payers }} {{ \App\Support\Plural::ru((int) $waitlist->votes_count, 'голоса', 'голосов', 'голосов') }}
                            @endif
                        </span>
                    </div>
                    @if($waitlist->earliest_start_at)
                        <p class="text-[11px] text-slate-500 leading-snug mb-3">
                            Старт не раньше {{ $waitlist->earliest_start_at->format('d.m.Y') }}.
                        </p>
                    @endif
                    @include('shop.partials.waitlist-join-actions', [
                        'item' => $waitlist,
                        'voted' => $waitlistVoted,
                    ])
                </div>
            @else
                <div class="text-center bg-[#1F2636]/30 rounded-xl py-4 mt-2 border border-[#1F2636]/50">
                    <i class="fas fa-lock text-slate-500 mb-1"></i>
                    <div class="text-slate-400 text-sm font-medium">Набор закрыт</div>
                </div>
            @endif

        </div>

    </div>
</div>